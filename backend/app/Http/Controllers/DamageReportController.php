<?php

namespace App\Http\Controllers;

use App\Models\DamageReport;
use App\Models\DisasterEvent;
use App\Models\Field;
use App\Services\Disaster\DisasterPresenter;
use App\Services\Disaster\LossEstimator;
use App\Services\Disaster\PrivateMedia;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Farmer damage reports (filed by the farmer or their agent) and the district officer's verification.
 * Photos and voice notes live on the private disk and are only ever streamed through this controller.
 */
class DamageReportController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private DisasterPresenter $present) {}

    public function store(Request $request, DisasterEvent $disaster, LossEstimator $estimator, PrivateMedia $media): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer', 'agent'), 403, __('disaster.not_allowed_report'));
        $data = $request->validate([
            'field_id' => ['required', 'integer'],
            'damage_type' => ['required', Rule::in(array_keys(config('disaster.damage_types')))],
            'loss_pct' => ['required', 'integer', 'min:0', 'max:100'],
            'crop' => ['nullable', Rule::in(array_keys(config('agri.crops')))],
            'note' => ['nullable', 'string', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:'.(int) config('disaster.photos.max')],
            'photos.*' => ['file', 'image', 'max:8192'],
            'voice' => ['nullable', 'file', 'max:5120', 'mimetypes:audio/webm,video/webm,audio/ogg,audio/mp4,audio/x-m4a,audio/aac,audio/mpeg,audio/wav,audio/x-wav'],
        ]);

        $field = Field::with('activeCycle')->find($data['field_id']);
        abort_unless($field && $field->isManagedBy($user), 404);
        abort_unless($disaster->acceptsReports(), 422, __('disaster.closed'));
        abort_unless($disaster->covers($field), 422, __('disaster.outside_area'));
        abort_if(DamageReport::where('disaster_event_id', $disaster->id)->where('field_id', $field->id)->exists(), 409, __('disaster.already_reported'));

        $cycle = $field->activeCycle;
        $crop = $cycle?->crop ?? ($data['crop'] ?? null);
        abort_unless($crop, 422, __('disaster.crop_needed'));
        $loss = $estimator->estimate($field, $cycle, $crop, (int) $data['loss_pct']);

        $dir = "disaster/{$disaster->id}/".Str::uuid();
        $stored = [];
        try {
            foreach ($request->file('photos', []) as $photo) {
                $stored[] = $media->storePhoto($photo, $dir);
            }
            $voice = $request->file('voice') ? $media->storeVoice($request->file('voice'), $dir) : null;

            $report = DB::transaction(fn () => DamageReport::create($loss + [
                'disaster_event_id' => $disaster->id,
                'field_id' => $field->id,
                'crop_cycle_id' => $cycle?->id,
                'farmer_id' => $field->farmer_id,
                'submitted_by' => $user->id,
                'damage_type' => $data['damage_type'],
                'loss_pct' => (int) $data['loss_pct'],
                'note' => $data['note'] ?? null,
                'photos' => $stored,
                'voice_path' => $voice,
                'district' => $field->district,
                'upazila' => $field->upazila,
                'is_demo' => (bool) $user->is_demo,
            ]));
        } catch (UniqueConstraintViolationException) {
            $media->delete([...$stored, $voice ?? null]);
            abort(409, __('disaster.already_reported'));
        } catch (\Throwable $e) {
            $media->delete([...$stored, $voice ?? null]);
            throw $e;
        }

        $report->load(['event', 'field', 'farmer', 'submitter']);

        return response()->json(['report' => $this->present->report($report, $user)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'adjusted', 'rejected', 'verified'])],
            'event' => ['nullable', 'integer'],
        ]);
        $base = fn () => DamageReport::query()->visibleTo($user)
            ->when($request->event, fn ($q, $id) => $q->where('disaster_event_id', $id));

        $reports = $base()
            ->when($request->status === 'verified', fn ($q) => $q->whereIn('status', DamageReport::VERIFIED))
            ->when($request->status && $request->status !== 'verified', fn ($q) => $q->where('status', $request->status))
            ->with(['event:id,name,type', 'field:id,name,village,lat,lng', 'farmer:id,name,phone', 'submitter:id,name', 'reviewer:id,name'])
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")->orderByDesc('id')
            ->take(200)->get();

        return response()->json([
            'reports' => $reports->map(fn ($r) => $this->present->report($r, $user)),
            'counts' => $base()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'can_verify' => $user->isRole('officer'),
        ]);
    }

    /** approve / adjust (new %, recomputed with the price stored at report time) / reject. Notes are required unless approving. */
    public function verify(Request $request, DamageReport $report, LossEstimator $estimator): JsonResponse
    {
        $user = $request->user();
        abort_unless($report->isVerifiableBy($user), 403, __('disaster.only_district_officer'));
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'adjust', 'reject'])],
            'loss_pct' => ['required_if:action,adjust', 'nullable', 'integer', 'min:0', 'max:100'],
            'note' => ['required_unless:action,approve', 'nullable', 'string', 'max:500'],
        ], ['note.required_unless' => __('disaster.note_required')]);

        $report = DB::transaction(function () use ($report, $data, $user, $estimator) {
            $locked = DamageReport::query()->lockForUpdate()->findOrFail($report->id);
            abort_unless($locked->status === 'pending', 409, __('disaster.already_reviewed'));

            $verified = match ($data['action']) {
                'approve' => ['verified_loss_pct' => $locked->loss_pct, 'verified_loss_kg' => $locked->loss_kg, 'verified_loss_bdt' => $locked->loss_bdt],
                'adjust' => ['verified_loss_pct' => (int) $data['loss_pct']] + collect($estimator->loss($locked->expected_kg, $locked->price_per_kg, (int) $data['loss_pct']))
                    ->mapWithKeys(fn ($v, $k) => ['verified_'.$k => $v])->all(),
                'reject' => ['verified_loss_pct' => null, 'verified_loss_kg' => null, 'verified_loss_bdt' => null],
            };
            $locked->forceFill($verified + [
                'status' => ['approve' => 'approved', 'adjust' => 'adjusted', 'reject' => 'rejected'][$data['action']],
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_note' => $data['note'] ?? null,
            ])->save();

            return $locked;
        });

        $report->load(['event:id,name,type', 'field:id,name,village,lat,lng', 'farmer:id,name,phone', 'submitter:id,name', 'reviewer:id,name']);

        return response()->json(['report' => $this->present->report($report, $user)]);
    }

    public function photo(Request $request, DamageReport $report, int $index, PrivateMedia $media): StreamedResponse
    {
        abort_unless($report->isVisibleTo($request->user()), 404);
        $path = ($report->photos ?? [])[$index] ?? null;
        abort_unless($path && $media->disk()->exists($path), 404);

        return $media->disk()->response($path, "damage-{$report->id}-{$index}.jpg", ['Content-Type' => 'image/jpeg'] + self::PRIVATE_HEADERS);
    }

    public function voice(Request $request, DamageReport $report, PrivateMedia $media): StreamedResponse
    {
        abort_unless($report->isVisibleTo($request->user()), 404);
        abort_unless($report->voice_path && $media->disk()->exists($report->voice_path), 404);

        return $media->disk()->response($report->voice_path, null, self::PRIVATE_HEADERS);
    }
}
