<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Liveness and readiness probes. Nothing here reveals hosts, credentials or
 * exception messages: failures are logged and reported as a plain "error".
 *
 * /api/health/live — the process answers (container healthcheck).
 * /api/health      — dependencies are usable (deploy gate, uptime monitor).
 *                    200 when ok or degraded, 503 when something is down.
 */
class HealthController extends Controller
{
    /** Below this much free space on the storage disk, uploads will start failing. */
    private const DISK_DOWN_BYTES = 200 * 1024 * 1024;

    private const DISK_DEGRADED_RATIO = 0.10;

    /** A job waiting this long means the worker is stuck or missing. */
    private const QUEUE_LAG_DEGRADED_SECONDS = 300;

    /** Weather syncs hourly; three missed runs is worth a look. */
    private const WEATHER_STALE_SECONDS = 3 * 3600;

    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok', 'time' => now()->toIso8601String()]);
    }

    public function show(): JsonResponse
    {
        $checks = [
            'database' => $this->database(),
            'queue' => $this->queue(),
            'disk' => $this->disk(),
            'weather' => $this->weather(),
        ];

        $states = array_column($checks, 'status');
        $status = in_array('down', $states, true) ? 'down' : (in_array('degraded', $states, true) ? 'degraded' : 'ok');

        return response()->json([
            'status' => $status,
            'time' => now()->toIso8601String(),
            'checks' => $checks,
        ], $status === 'down' ? 503 : 200);
    }

    private function database(): array
    {
        try {
            $start = hrtime(true);
            DB::select('select 1');

            return ['status' => 'ok', 'latency_ms' => round((hrtime(true) - $start) / 1e6, 1)];
        } catch (Throwable $e) {
            Log::error('health.database_failed', ['exception' => $e::class]);

            return ['status' => 'down', 'error' => 'unreachable'];
        }
    }

    private function queue(): array
    {
        $driver = (string) config('queue.default');
        if ($driver !== 'database') {
            return ['status' => 'ok', 'driver' => $driver];
        }

        try {
            $jobsTable = config('queue.connections.database.table', 'jobs');
            $failedTable = config('queue.failed.table', 'failed_jobs');

            $pending = DB::table($jobsTable)->whereNull('reserved_at')->count();
            $oldest = DB::table($jobsTable)->whereNull('reserved_at')->min('available_at');
            $lag = $oldest ? max(0, now()->getTimestamp() - (int) $oldest) : 0;
            $failed = Schema::hasTable($failedTable) ? DB::table($failedTable)->count() : null;

            return [
                'status' => $lag > self::QUEUE_LAG_DEGRADED_SECONDS ? 'degraded' : 'ok',
                'driver' => $driver,
                'pending' => $pending,
                'oldest_pending_seconds' => $lag,
                'failed' => $failed,
            ];
        } catch (Throwable $e) {
            Log::error('health.queue_failed', ['exception' => $e::class]);

            return ['status' => 'degraded', 'driver' => $driver, 'error' => 'unavailable'];
        }
    }

    private function disk(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free === false || $total === false || $total <= 0) {
            return ['status' => 'degraded', 'error' => 'unavailable'];
        }

        $ratio = $free / $total;
        $status = $free < self::DISK_DOWN_BYTES ? 'down' : ($ratio < self::DISK_DEGRADED_RATIO ? 'degraded' : 'ok');

        return [
            'status' => $status,
            'free_mb' => (int) floor($free / 1048576),
            'free_percent' => round($ratio * 100, 1),
        ];
    }

    private function weather(): array
    {
        try {
            $last = DB::table('fields')->max('weather_synced_at');
        } catch (Throwable) {
            return ['status' => 'ok', 'last_sync' => null];
        }

        if (! $last) {
            // No fields synced yet (fresh install); not a fault.
            return ['status' => 'ok', 'last_sync' => null];
        }

        $at = Carbon::parse($last);
        $age = max(0, now()->getTimestamp() - $at->getTimestamp());

        return [
            'status' => $age > self::WEATHER_STALE_SECONDS ? 'degraded' : 'ok',
            'last_sync' => $at->toIso8601String(),
            'age_seconds' => $age,
        ];
    }
}
