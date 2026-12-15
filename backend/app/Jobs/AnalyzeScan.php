<?php

namespace App\Jobs;

use App\Models\Scan;
use App\Services\CropGuard;
use App\Services\ScanPhotos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs Crop Guard on a scan outside the upload request, so a slow AI never times out the
 * farmer's phone. CropGuard already falls back to the colour check when Nova fails; if the
 * job itself keeps failing, failed() stores the colour check so the scan still reaches the
 * officer's queue.
 */
class AnalyzeScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 85; // below the database queue's retry_after (90 s)

    public array $backoff = [10, 30];

    public function __construct(public int $scanId) {}

    public function handle(CropGuard $guard, ScanPhotos $photos): void
    {
        $scan = Scan::with('photos', 'cycle')->find($this->scanId);
        if (! $scan || $scan->status !== 'analyzing') {
            return;
        }

        $ai = $guard->analyze($this->paths($scan, $photos), $scan->cycle?->crop);
        $this->finish($scan, $ai);
    }

    public function failed(?Throwable $e): void
    {
        $scan = Scan::with('photos')->find($this->scanId);
        if ($scan && $scan->status === 'analyzing') {
            $this->finish($scan, app(CropGuard::class)->colourCheck($this->paths($scan, app(ScanPhotos::class))));
        }
    }

    private function finish(Scan $scan, array $ai): void
    {
        // Only move on from "analyzing": an officer may have reviewed it while the AI ran.
        Scan::whereKey($scan->id)->where('status', 'analyzing')->first()
            ?->update(['ai' => $ai, 'status' => 'pending']);
    }

    private function paths(Scan $scan, ScanPhotos $photos): array
    {
        return $scan->photos->map(fn ($p) => $photos->path($p->path))->filter()->values()->all();
    }
}
