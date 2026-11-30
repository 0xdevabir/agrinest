<?php

namespace App\Providers;

use App\Jobs\DetectOutbreaks;
use App\Models\Scan;
use Illuminate\Support\ServiceProvider;

/**
 * Outbreak Radar wiring: an officer's verdict on a scan re-runs detection (after the review's
 * transaction commits), so a confirmed cluster is flagged at once instead of at the next 30-minute run.
 */
class OutbreakServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Scan::updated(function (Scan $scan) {
            if (! config('outbreak.enabled', true)) {
                return;
            }
            if ($scan->wasChanged('verdict') || ($scan->wasChanged('status') && $scan->status === 'reviewed')) {
                DetectOutbreaks::dispatch()->afterCommit();
            }
        });
    }
}
