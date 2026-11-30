<?php

namespace App\Jobs;

use App\Services\Outbreak\OutbreakDetector;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One Outbreak Radar pass. Queued after a verdict; a failure is logged, never thrown back at the officer. */
class DetectOutbreaks implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function handle(OutbreakDetector $detector): void
    {
        try {
            $detector->run();
        } catch (Throwable $e) {
            Log::error('outbreak.detect failed', ['error' => $e->getMessage()]);
        }
    }
}
