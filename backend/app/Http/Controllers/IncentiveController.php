<?php

namespace App\Http\Controllers;

use App\Models\IncentiveBeneficiary;
use App\Models\IncentiveProgram;
use App\Models\User;
use App\Services\IncentiveEligibility;
use App\Services\Otp;
use App\Support\Area;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * G1 incentive distribution: district officers (or admins) open a program, every officer approves
 * farmers in their own area, and a handover counts only after the farmer reads back an SMS code.
 */
class IncentiveController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isRole('farmer')) {
            // A farmer sees only what they are entitled to, never other farmers.
            $mine = IncentiveBeneficiary::with('program')->where('farmer_id', $user->id)->latest('id')->get();

            return response()->json(['entitlements' => $mine->map(fn ($b) => ['status' => $b->status, 'program_status' => $b->program->status, 'distributed_at' => $b->distributed_at?->toIso8601String()] + $this->programOut($b->program))]);
        }
        abort_unless($user->isRole('officer', 'admin'), 403);

        $programs = IncentiveProgram::query()
            ->when(! $user->isRole('admin'), fn ($q) => $q->where(fn ($q) => $q->where('district', $user->district)->orWhereNull('district')))
            ->withCount([
                'beneficiaries as eligible' => fn ($q) => $q->visibleTo($user),
                'beneficiaries as approved' => fn ($q) => $q->visibleTo($user)->whereIn('status', ['approved', 'distributed']),
                'beneficiaries as distributed' => fn ($q) => $q->visibleTo($user)->where('status', 'distributed'),
            ])->latest('id')->get();

        return response()->json([
            'programs' => $programs->map(fn ($p) => $this->programOut($p) + ['counts' => ['eligible' => $p->eligible, 'approved' => $p->approved, 'distributed' => $p->distributed]]),
            'can_create' => $user->isRole('admin') || $user->officerLevel() === 'district',
        ]);
    }

    public function store(Request $request, IncentiveEligibility $eligibility): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('admin') || ($user->isRole('officer') && $user->officerLevel() === 'district'), 403);
        $data = $request->validate([
            'name_bn' => 'required|string|max:120',
            'name_en' => 'nullable|string|max:120',
            'crop' => ['required', Rule::in(array_keys(config('agri.crops')))],
            'upazila' => 'nullable|string|max:80',
            'min_acres' => 'nullable|numeric|min:0|max:1000',
            'max_acres' => 'nullable|numeric|min:0.01|max:1000',
            'items' => 'required|array|min:1|max:6',
            'items.*.name_bn' => 'required|string|max:60',
            'items.*.name_en' => 'nullable|string|max:60',
            'items.*.qty' => 'required|numeric|min:0.01|max:100000',
            'items.*.unit' => 'required|string|max:20',
            'ends_on' => 'nullable|date|after:today',
        ]);

        abort_if(isset($data['max_acres']) && $data['max_acres'] < ($data['min_acres'] ?? 0), 422, __('agrinest.incentive.bad_range'));
        $district = $user->isRole('admin') ? $request->validate(['district' => 'nullable|string|max:60'])['district'] ?? null : $user->district;
        $program = DB::transaction(function () use ($data, $user, $eligibility, $district) {
            $program = IncentiveProgram::create([
                ...$data,
                'district' => $district,
                'upazila' => isset($data['upazila']) ? Area::upazila($data['upazila']) : null,
                'min_acres' => $data['min_acres'] ?? 0,
                'created_by' => $user->id,
            ]);
            $eligibility->refresh($program);

            return $program;
        });

        return response()->json(['program' => $this->programOut($program) + ['eligible' => $program->beneficiaries()->count()]], 201);
    }

    public function show(Request $request, IncentiveProgram $program): JsonResponse
    {
        $user = $request->user();
        abort_unless($program->isManagedBy($user), 403);
        $rows = $program->beneficiaries()->visibleTo($user)->with('farmer:id,name,village,union_name', 'field:id,name,union_name')->orderBy('status')->orderBy('id')->limit(1000)->get();

        return response()->json([
            'program' => $this->programOut($program),
            // No phone numbers: the officer confirms handover by the code the farmer reads out.
            'beneficiaries' => $rows->map(fn ($b) => [
                'id' => $b->id, 'farmer' => $b->farmer?->name, 'village' => $b->farmer?->village, 'union' => $b->field?->union_name ?? $b->farmer?->union_name,
                'field' => $b->field?->name, 'acres' => $b->acres, 'status' => $b->status, 'flags' => $b->flags ?? [], 'reason' => $b->reason,
                'distributed_at' => $b->distributed_at?->toIso8601String(),
            ]),
        ]);
    }

    /** Approve several at once, or reject one with a reason. */
    public function decide(Request $request, IncentiveProgram $program): JsonResponse
    {
        $user = $request->user();
        abort_unless($program->isManagedBy($user) && $program->status === 'open', 403);
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer',
            'decision' => 'required|in:approve,reject',
            'reason' => 'required_if:decision,reject|nullable|string|max:200',
        ]);

        $rows = $program->beneficiaries()->visibleTo($user)->whereIn('id', $data['ids'])->whereIn('status', ['eligible', 'approved', 'rejected'])->get();
        foreach ($rows as $b) {
            $b->update($data['decision'] === 'approve'
                ? ['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(), 'reason' => null]
                : ['status' => 'rejected', 'reason' => $data['reason'], 'approved_by' => $user->id, 'approved_at' => now()]);
        }

        return response()->json(['updated' => $rows->count()]);
    }

    /** Texts the farmer a code; they read it out only once the items are in their hands. */
    public function sendCode(Request $request, IncentiveBeneficiary $beneficiary, Otp $otp): JsonResponse
    {
        $user = $this->handover($request, $beneficiary);
        $code = $otp->issue($beneficiary->farmer, 'incentive', 'otp_incentive', ['program' => $beneficiary->program->name_bn]);
        $out = ['sent' => true];
        if (config('services.sms.driver') === 'log' && ! app()->isProduction()) {
            $out['dev_code'] = $code; // local demos have no SMS gateway
        }

        return response()->json($out);
    }

    public function distribute(Request $request, IncentiveBeneficiary $beneficiary, Otp $otp): JsonResponse
    {
        $user = $this->handover($request, $beneficiary);
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        abort_unless($otp->check($beneficiary->farmer, 'incentive', $code), 422, __('agrinest.auth.otp_invalid'));

        $beneficiary->update(['status' => 'distributed', 'distributed_by' => $user->id, 'distributed_at' => now()]);

        return response()->json(['status' => 'distributed', 'distributed_at' => $beneficiary->distributed_at->toIso8601String()]);
    }

    /** CSV for the upazila/district office, in the officer's own area. */
    public function export(Request $request, IncentiveProgram $program): StreamedResponse
    {
        $user = $request->user();
        abort_unless($program->isManagedBy($user), 403);
        $query = $program->beneficiaries()->visibleTo($user)->with('farmer:id,name,village,union_name,upazila', 'field:id,union_name');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}"); // Excel reads Bangla as UTF-8
            fputcsv($out, ['id', 'farmer', 'village', 'union', 'upazila', 'acres', 'status', 'flags', 'reason', 'distributed_at']);
            $query->chunkById(500, function ($rows) use ($out) {
                foreach ($rows as $b) {
                    fputcsv($out, [$b->id, $b->farmer?->name, $b->farmer?->village, $b->field?->union_name ?? $b->farmer?->union_name, $b->farmer?->upazila,
                        $b->acres, $b->status, implode('|', $b->flags ?? []), $b->reason, $b->distributed_at?->toIso8601String()]);
                }
            });
            fclose($out);
        }, "incentive-{$program->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function handover(Request $request, IncentiveBeneficiary $beneficiary): User
    {
        $user = $request->user();
        $beneficiary->loadMissing('program', 'farmer');
        abort_unless($beneficiary->program->isManagedBy($user) && IncentiveBeneficiary::whereKey($beneficiary->id)->visibleTo($user)->exists(), 403);
        abort_unless($beneficiary->status === 'approved', 409, __('agrinest.incentive.not_approved'));

        return $user;
    }

    private function programOut(IncentiveProgram $p): array
    {
        return ['id' => $p->id, 'name_bn' => $p->name_bn, 'name_en' => $p->name_en ?? $p->name_bn, 'crop' => $p->crop, 'district' => $p->district, 'upazila' => $p->upazila,
            'min_acres' => $p->min_acres, 'max_acres' => $p->max_acres, 'items' => $p->items, 'status' => $p->status, 'ends_on' => $p->ends_on?->toDateString()];
    }
}
