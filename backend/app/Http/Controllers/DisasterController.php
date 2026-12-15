<?php

namespace App\Http\Controllers;

use App\Jobs\NotifyDisasterArea;
use App\Models\DamageReport;
use App\Models\DisasterEvent;
use App\Models\Field;
use App\Models\User;
use App\Services\Audit;
use App\Services\Disaster\DisasterPresenter;
use App\Services\Disaster\DisasterSummary;
use App\Support\Csv;
use App\Support\Districts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Disaster Shield events: declare (officer for own district, admin anywhere), confirm a weather
 * suggestion, close, and the district → upazila loss summary with CSV and printable exports.
 * Everyone signed in can see active and closed events; suggestions only reach those who manage them.
 */
class DisasterController extends Controller
{
    public function __construct(private DisasterPresenter $present) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['status' => ['nullable', Rule::in(['suggested', 'active', 'closed'])]]);

        $events = $this->withStats(DisasterEvent::query())
            ->with('declarer:id,name')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'suggested' THEN 1 ELSE 2 END")
            ->orderByDesc('starts_on')->orderByDesc('id')
            ->take(100)->get()
            // A suggestion is unconfirmed: only the officers and admins who decide on it see it.
            ->filter(fn ($e) => $e->status !== 'suggested' || $e->isManagedBy($user))
            ->values();

        $mine = $this->myFields($user, $events->where('status', 'active'));

        return response()->json([
            'events' => $events->map(fn ($e) => $this->present->event($e, $user) + ['my_fields' => $mine[$e->id] ?? []]),
            'can_declare' => $user->isRole('officer', 'admin'),
            'types' => config('disaster.types'),
            'damage_types' => config('disaster.damage_types'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer', 'admin'), 403, __('disaster.not_allowed_declare'));
        $data = $request->validate([
            'type' => ['required', Rule::in(DisasterEvent::TYPES)],
            'name' => ['required', 'string', 'max:120'],
            'districts' => ['required', 'array', 'min:1', 'max:20'],
            'districts.*' => ['required', 'string', 'max:60'],
            'upazilas' => ['nullable', 'array', 'max:60'],
            'upazilas.*' => ['required', 'string', 'max:60'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $districts = collect($data['districts'])->map(function ($d) {
            return Districts::normalize($d) ?? throw ValidationException::withMessages(['districts' => [__('disaster.unknown_district', ['name' => $d])]]);
        })->unique()->values()->all();
        if ($user->isRole('officer')) {
            abort_unless($districts === [$user->district], 403, __('disaster.own_district_only'));
        }

        $event = DisasterEvent::create([
            'type' => $data['type'],
            'name' => trim($data['name']),
            'districts' => $districts,
            'upazilas' => collect($data['upazilas'] ?? [])->map(fn ($u) => trim($u))->filter()->unique()->values()->all(),
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'] ?? null,
            'status' => 'active',
            'source' => 'manual',
            'declared_by' => $user->id,
            'note' => $data['note'] ?? null,
        ]);
        NotifyDisasterArea::dispatch($event->id)->afterCommit();

        return response()->json(['event' => $this->present->event($event->load('declarer:id,name'), $user)], 201);
    }

    public function show(Request $request, DisasterEvent $disaster): JsonResponse
    {
        $user = $request->user();
        abort_if($disaster->status === 'suggested' && ! $disaster->isManagedBy($user), 404);
        $event = $this->withStats(DisasterEvent::query())->with('declarer:id,name')->findOrFail($disaster->id);
        $mine = $this->myFields($user, collect([$event])->where('status', 'active'));

        return response()->json([
            'event' => $this->present->event($event, $user) + ['my_fields' => $mine[$event->id] ?? []],
            'types' => config('disaster.types'),
            'damage_types' => config('disaster.damage_types'),
        ]);
    }

    /** Confirms a weather suggestion: from here on farmers are told and reports are taken. */
    public function activate(Request $request, DisasterEvent $disaster): JsonResponse
    {
        $user = $request->user();
        abort_unless($disaster->isManagedBy($user), 403, __('disaster.not_allowed_declare'));
        abort_unless($disaster->status === 'suggested', 409, __('disaster.not_suggested'));
        $disaster->update(['status' => 'active', 'declared_by' => $user->id, 'starts_on' => min($disaster->starts_on, today())]);
        NotifyDisasterArea::dispatch($disaster->id)->afterCommit();

        return response()->json(['event' => $this->present->event($disaster->fresh('declarer'), $user)]);
    }

    public function close(Request $request, DisasterEvent $disaster): JsonResponse
    {
        $user = $request->user();
        abort_unless($disaster->isManagedBy($user), 403, __('disaster.not_allowed_declare'));
        abort_unless(in_array($disaster->status, ['active', 'suggested'], true), 409, __('disaster.not_active'));
        $disaster->update(['status' => 'closed', 'ends_on' => $disaster->ends_on ?? today()]);

        return response()->json(['event' => $this->present->event($disaster->fresh('declarer'), $user)]);
    }

    public function summary(Request $request, DisasterEvent $disaster, DisasterSummary $summary): JsonResponse
    {
        $scope = $this->scope($request->user(), $disaster);

        return response()->json(['summary' => $summary->build($disaster, $scope)]);
    }

    /**
     * Upazila-level rows for relief and insurers. `?detail=1` adds one row per report for the district
     * officer, who needs names and phones to verify and distribute relief; admins never get them.
     * The footer carries the audit entry recording this export: its hash is the chain head at that moment.
     */
    public function exportCsv(Request $request, DisasterEvent $disaster, DisasterSummary $summary, Audit $audit): StreamedResponse
    {
        $user = $request->user();
        $scope = $this->scope($user, $disaster);
        $data = $summary->build($disaster, $scope);
        $detail = $request->boolean('detail') && $user->isRole('officer');
        $reports = $detail ? $this->beneficiaries($disaster, $user, false) : collect();

        $rows = [['level', 'district', 'upazila', 'crop', 'farmers', 'reports', 'pending', 'verified', 'rejected', 'hectares', 'verified_hectares', 'claimed_loss_kg', 'claimed_loss_bdt', 'verified_loss_kg', 'verified_loss_tonnes', 'verified_loss_bdt']];
        $line = fn (string $level, ?string $d, ?string $u, ?string $c, array $x) => [
            $level, $d, $u, $c, $x['farmers'] ?? null, $x['reports'], $x['pending'], $x['verified'], $x['rejected'], $x['hectares'], $x['verified_hectares'],
            $x['claimed_loss_kg'], $x['claimed_loss_bdt'], $x['verified_loss_kg'], $x['verified_loss_tonnes'], $x['verified_loss_bdt'],
        ];
        $rows[] = $line('total', $scope, null, null, $data['totals']);
        foreach ($data['districts'] as $d) {
            $rows[] = $line('district', $d['district'], null, null, $d);
            foreach ($d['upazilas'] as $u) {
                $rows[] = $line('upazila', $d['district'], $u['upazila'], null, $u);
                foreach ($u['crops'] as $c) {
                    $rows[] = $line('upazila_crop', $d['district'], $u['upazila'], $c['crop'], $c);
                }
            }
        }
        if ($detail) {
            $rows[] = [];
            $rows[] = ['report_id', 'status', 'farmer', 'phone', 'field', 'village', 'upazila', 'crop', 'damage_type', 'loss_pct', 'area_acres', 'loss_kg', 'loss_bdt', 'verified_loss_pct', 'verified_loss_kg', 'verified_loss_bdt', 'reviewed_at'];
            foreach ($reports as $r) {
                $rows[] = [
                    $r->id, $r->status, $r->farmer?->name, $r->farmer?->phone, $r->field?->name, $r->field?->village, $r->upazila, $r->crop, $r->damage_type, $r->loss_pct,
                    $r->area_acres, $r->loss_kg, $r->loss_bdt, $r->verified_loss_pct, $r->verified_loss_kg, $r->verified_loss_bdt, $r->reviewed_at?->toIso8601String(),
                ];
            }
        }

        $sha = hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $entry = $audit->record('disaster.exported', $disaster, ['after' => ['format' => 'csv', 'scope' => $scope ?? 'national', 'detail' => $detail, 'content_sha256' => $sha]]);
        $chain = $audit->verify();

        return response()->streamDownload(function () use ($rows, $disaster, $entry, $chain, $sha) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Lets Excel read Bangla as UTF-8.
            Csv::row($out, ['AgriNest Disaster Shield', $disaster->name, $disaster->type, $disaster->starts_on?->toDateString(), $disaster->ends_on?->toDateString()]);
            foreach ($rows as $row) {
                Csv::row($out, $row);
            }
            Csv::row($out, []);
            Csv::row($out, ['audit_entry_id', $entry->id]);
            Csv::row($out, ['audit_chain_head', $entry->hash]);
            Csv::row($out, ['audit_chain_ok', $chain['ok'] ? 'yes' : 'no']);
            Csv::row($out, ['content_sha256', $sha]);
            Csv::row($out, ['generated_at', now()->toIso8601String()]);
            fclose($out);
        }, 'agrinest-disaster-'.$disaster->id.'-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** A printable Bangla report in the DAE style. Officers also get their district's verified beneficiary list. */
    public function report(Request $request, DisasterEvent $disaster, DisasterSummary $summary, Audit $audit): Response
    {
        $user = $request->user();
        $scope = $this->scope($user, $disaster);
        $data = $summary->build($disaster, $scope);
        $beneficiaries = $user->isRole('officer') ? $this->beneficiaries($disaster, $user, true) : collect();

        $sha = hash('sha256', json_encode([$data, $beneficiaries->pluck('id')], JSON_UNESCAPED_UNICODE));
        $entry = $audit->record('disaster.exported', $disaster, ['after' => ['format' => 'html', 'scope' => $scope ?? 'national', 'content_sha256' => $sha]]);

        $html = view('disaster.report', [
            'event' => $disaster,
            'type' => config("disaster.types.{$disaster->type}"),
            'summary' => $data,
            'beneficiaries' => $beneficiaries,
            'damageTypes' => config('disaster.damage_types'),
            'crops' => config('agri.crops'),
            'user' => $user,
            'entry' => $entry,
            'chain' => $audit->verify(),
            'sha' => $sha,
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:",
        ]);
    }

    /** Admin: national. Officer: own district, and only for events touching it. Others: aggregates are not theirs to see. */
    private function scope(User $user, DisasterEvent $event): ?string
    {
        if ($user->isRole('admin')) {
            return null;
        }
        abort_unless($user->isRole('officer') && $event->isManagedBy($user), 403, __('disaster.officers_only'));

        return $user->district;
    }

    /** Named farmers (with phones) only from the officer's own area: a union officer gets their union. */
    private function beneficiaries(DisasterEvent $event, User $officer, bool $verifiedOnly): Collection
    {
        return DamageReport::query()->where('disaster_event_id', $event->id)->visibleTo($officer)
            ->when($verifiedOnly, fn ($q) => $q->whereIn('status', DamageReport::VERIFIED))
            ->with(['farmer:id,name,phone', 'field:id,name,village'])
            ->orderBy('upazila')->orderBy('id')->get();
    }

    private function withStats(Builder $query): Builder
    {
        $verified = fn ($q) => $q->whereIn('status', DamageReport::VERIFIED);

        return $query->withCount([
            'reports',
            'reports as pending_count' => fn ($q) => $q->where('status', 'pending'),
            'reports as verified_count' => $verified,
        ])
            ->withSum(['reports as verified_kg' => $verified], 'verified_loss_kg')
            ->withSum(['reports as verified_bdt' => $verified], 'verified_loss_bdt');
    }

    /**
     * For a farmer or agent: their fields inside each active event, and whether each is already reported.
     * Two queries in all, whatever the number of events.
     *
     * @return array<int, list<array{id: int, name: string, farmer_id: int, report_id: int|null, report_status: string|null}>>
     */
    private function myFields(User $user, Collection $active): array
    {
        if (! $user->isRole('farmer', 'agent') || $active->isEmpty()) {
            return [];
        }
        $fields = Field::query()->visibleTo($user)
            ->whereIn('district', $active->flatMap(fn ($e) => $e->districts ?? [])->unique()->values())
            ->with('farmer:id,name')
            ->get(['id', 'name', 'farmer_id', 'district', 'upazila', 'village']);
        if ($fields->isEmpty()) {
            return [];
        }
        $reports = DamageReport::query()->whereIn('disaster_event_id', $active->pluck('id'))->whereIn('field_id', $fields->pluck('id'))
            ->get(['id', 'disaster_event_id', 'field_id', 'status'])
            ->keyBy(fn ($r) => $r->disaster_event_id.':'.$r->field_id);

        $out = [];
        foreach ($active as $event) {
            foreach ($fields as $f) {
                if (! $event->covers($f)) {
                    continue;
                }
                $r = $reports[$event->id.':'.$f->id] ?? null;
                $out[$event->id][] = [
                    'id' => $f->id,
                    'name' => $f->name,
                    'village' => $f->village,
                    'farmer_id' => $f->farmer_id,
                    'farmer' => $f->farmer?->name,
                    'report_id' => $r?->id,
                    'report_status' => $r?->status,
                ];
            }
        }

        return $out;
    }
}
