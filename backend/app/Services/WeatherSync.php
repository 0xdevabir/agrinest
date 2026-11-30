<?php

namespace App\Services;

use App\Models\Field;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps each field's forecast and weather risk fresh.
 *
 * Order: Atlas (skipped while its circuit breaker is open) → Open-Meteo → the last good snapshot.
 * The stored snapshot carries `source` (atlas | open_meteo) and `cached` (true when the
 * live sources failed and the old snapshot is being kept), so the UI can show a "cached" label.
 */
class WeatherSync
{
    public function __construct(
        private AtlasClient $atlas,
        private OpenMeteoClient $openMeteo,
        private Agronomy $agronomy,
    ) {}

    public function sync(Field $field): void
    {
        $weather = $this->fetch($field->lat, $field->lng);

        if (! $weather) {
            // Keep the last good snapshot so the UI can show it, but say it is not live.
            if (is_array($field->weather) && empty($field->weather['cached'])) {
                $field->forceFill(['weather' => ['cached' => true] + $field->weather])->save();
            }

            return;
        }

        $field->forceFill([
            'weather' => $weather + ['cached' => false],
            'weather_risk' => $this->agronomy->assessWeather($weather)['risk'],
            'weather_synced_at' => now(),
        ])->save();
    }

    /** A forecast from the first source that answers, or null. */
    public function fetch(float $lat, float $lng): ?array
    {
        $breaker = new WeatherCircuitBreaker('atlas');
        if (! $breaker->isOpen()) {
            $weather = $this->atlas->forecast($lat, $lng);
            if ($weather) {
                $breaker->success();

                return $weather + ['source' => 'atlas'];
            }
            $breaker->failure();
        }

        return $this->openMeteo->forecast($lat, $lng);
    }

    /**
     * The hourly job: every field, in chunks, with a time budget. One bad field never stops the run.
     *
     * @return array{synced: int, failed: int, skipped: int}
     */
    public function syncAll(int $budgetSeconds = 1500): array
    {
        $started = microtime(true);
        $counts = ['synced' => 0, 'failed' => 0, 'skipped' => 0];

        Field::query()->chunkById(100, function ($fields) use ($started, $budgetSeconds, &$counts) {
            foreach ($fields as $field) {
                if (microtime(true) - $started > $budgetSeconds) {
                    $counts['skipped']++;

                    continue;
                }
                try {
                    $this->sync($field);
                    $counts['synced']++;
                } catch (Throwable $e) {
                    $counts['failed']++;
                    Log::warning('weather.sync failed for field', ['field' => $field->id, 'error' => $e->getMessage()]);
                }
            }
        });

        return $counts;
    }
}
