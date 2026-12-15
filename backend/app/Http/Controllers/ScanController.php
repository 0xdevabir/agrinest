<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeScan;
use App\Models\Field;
use App\Models\Guidance;
use App\Models\Scan;
use App\Models\ScanPhoto;
use App\Services\Agronomy;
use App\Services\Game;
use App\Services\Presenter;
use App\Services\ReviewCopilot;
use App\Services\ScanPhotos;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ScanController extends Controller
{
    /** Pending scans the officer queue returns, most severe first. */
    private const QUEUE_LIMIT = 100;

    public function __construct(private Presenter $present, private Agronomy $agronomy) {}

    /**
     * Saves the photos and answers at once with status "analyzing"; AnalyzeScan adds the AI's
     * first look. A retry that sends the same Idempotency-Key gets the scan it already created.
     */
    public function store(Request $request, Field $field, Game $game, ScanPhotos $photos): JsonResponse
    {
        $user = $request->user();
        abort_unless($field->isManagedBy($user), 403);

        $key = $this->idempotencyKey($request);
        if ($key && $existing = $this->existing($user->id, $key, $field)) {
            return $existing;
        }

        $data = $request->validate([
            'photos' => 'required|array|min:1|max:6',
            'photos.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:8192',
            'note' => 'nullable|string|max:1000',
        ]);

        $cycle = $field->activeCycle;
        $stored = [];
        try {
            foreach ($request->file('photos') as $file) {
                $stored[] = $photos->store($file, $field->id);
            }
            $scan = DB::transaction(function () use ($user, $field, $cycle, $data, $stored, $key) {
                $scan = Scan::create([
                    'field_id' => $field->id,
                    'crop_cycle_id' => $cycle?->id,
                    'submitted_by' => $user->id,
                    'note' => $data['note'] ?? null,
                    'ai' => null,
                    'status' => 'analyzing',
                    'idempotency_key' => $key,
                ]);
                $scan->photos()->createMany(array_map(fn ($path) => ['path' => $path], $stored));
                // The map colour waits for the officer: the AI's first look is only a hint.
                $field->forceFill(['last_scan_at' => $scan->created_at])->save();

                return $scan;
            });
        } catch (UniqueConstraintViolationException) {
            // Two copies of the same upload raced; the other one won.
            $photos->delete($stored);

            return $this->existing($user->id, (string) $key, $field) ?? abort(409);
        } catch (\Throwable $e) {
            $photos->delete($stored);

            throw $e;
        }

        AnalyzeScan::dispatch($scan->id);
        $game->award($field->farmer, 'scan', $field->id.'-'.today()->toDateString());

        return response()->json(['scan' => $this->present->scan($scan->fresh(['photos', 'submitter']))], 201);
    }

    /** One scan, for the app to poll while the AI works. */
    public function show(Request $request, Scan $scan): JsonResponse
    {
        abort_unless($scan->field->isVisibleTo($request->user()), 403);

        return response()->json(['scan' => $this->present->scan($scan->load('photos', 'submitter', 'reviewer'))]);
    }

    /** Streams a private photo. The signed URL Presenter hands out is the permission. */
    public function photo(Scan $scan, ScanPhoto $photo, ScanPhotos $photos): BinaryFileResponse
    {
        abort_unless($photo->scan_id === $scan->id, 404);
        $path = $photos->path($photo->path);
        abort_unless($path, 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The officer's review queue: most severe AI findings first, then oldest first. */
    public function queue(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403);

        $scans = Scan::where('status', 'pending')
            ->whereHas('field', fn ($q) => $q->visibleTo($user))
            ->with('photos', 'submitter', 'reviewer', 'field.farmer', 'field.activeCycle')
            ->orderByRaw("CASE severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 WHEN 'low' THEN 2 WHEN 'none' THEN 3 ELSE 2 END")
            ->oldest()->oldest('id')
            ->take(self::QUEUE_LIMIT)->get();

        return response()->json(['scans' => $scans->map(fn ($s) => $this->present->scan($s) + ['field' => $this->present->field($s->field)])]);
    }

    /** G2: the Copilot's draft verdict and message; `diagnosis` redrafts it for the officer's own call. */
    public function draft(Request $request, Scan $scan, ReviewCopilot $copilot): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer') && $scan->field()->visibleTo($user)->exists(), 403);
        $diagnosis = $request->validate(['diagnosis' => ['nullable', Rule::in(array_keys(config('agri.diseases')))]])['diagnosis'] ?? null;

        return response()->json(['draft' => $copilot->draft($scan, $diagnosis)]);
    }

    public function review(Request $request, Scan $scan): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer') && $scan->field->isVisibleTo($user), 403);
        // The officer may answer before the AI does; the AI result is then ignored.
        abort_unless(in_array($scan->status, ['pending', 'analyzing'], true), 409, __('agrinest.scan.already_reviewed'));

        $data = $request->validate([
            'verdict' => ['required', Rule::in(['healthy', 'watch', 'treat', 'urgent'])],
            // The officer confirms or corrects what the AI saw; this becomes a training label.
            'diagnosis' => ['nullable', Rule::in(array_keys(config('agri.diseases')))],
            'title' => 'required|string|max:120',
            'body' => 'required|string|max:2000',
            'due_on' => 'nullable|date|after_or_equal:today',
        ]);

        DB::transaction(function () use ($scan, $user, $data) {
            $locked = Scan::lockForUpdate()->findOrFail($scan->id);
            abort_unless(in_array($locked->status, ['pending', 'analyzing'], true), 409, __('agrinest.scan.already_reviewed'));
            $locked->update([
                'status' => 'reviewed',
                'verdict' => $data['verdict'],
                'officer_label' => $data['diagnosis'] ?? null,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);
            Guidance::create([
                'field_id' => $locked->field_id,
                'officer_id' => $user->id,
                'scan_id' => $locked->id,
                'priority' => $data['verdict'] === 'urgent' ? 'urgent' : 'normal',
                'title' => $data['title'],
                'body' => $data['body'],
                'due_on' => $data['due_on'] ?? null,
            ]);
            // Only the latest reviewed scan decides how the land looks on the map.
            $latestReviewed = $locked->field->scans()->where('status', 'reviewed')->latest('id')->value('id');
            if ($latestReviewed === $locked->id) {
                $this->agronomy->applyScan($locked->field, $locked);
            }
        });

        return response()->json(['scan' => $this->present->scan($scan->fresh(['photos', 'submitter', 'reviewer']))]);
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        return $key !== '' && preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $key) ? $key : null;
    }

    /** The scan this user already made with this key, as a 200 answer; 409 if it was for other land. */
    private function existing(int $userId, string $key, Field $field): ?JsonResponse
    {
        $scan = Scan::where('submitted_by', $userId)->where('idempotency_key', $key)->first();
        if (! $scan) {
            return null;
        }
        abort_unless($scan->field_id === $field->id, 409, __('agrinest.scan.key_reused'));

        return response()->json(['scan' => $this->present->scan($scan->load('photos', 'submitter', 'reviewer')), 'replayed' => true]);
    }
}
