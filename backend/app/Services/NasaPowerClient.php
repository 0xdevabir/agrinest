<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NASA POWER daily agro-climate data (community=AG, free, no key):
 * max/min temperature, rainfall and solar radiation for the last ~90 days at a point.
 * POWER's grid is ~0.5°, so results are cached per 0.5° cell for a week.
 *
 * YieldMax only reads the cache (yieldFactor), so estimating yield never waits on NASA;
 * `agrinest:nasa-power:warm` fills the cache. Off unless agri.yield.use_nasa_power is true.
 */
class NasaPowerClient
{
    private const PARAMS = 'T2M_MAX,T2M_MIN,PRECTOTCORR,ALLSKY_SFC_SW_DWN';

    private const HEAT_STRESS_C = 35.0;

    /** @return array{source: string, cached: bool, days: array<string, array<string, float|null>>}|null */
    public function daily(float $lat, float $lng, int $days = 90): ?array
    {
        $key = $this->key($lat, $lng);
        if ($cached = Cache::get($key)) {
            return ['cached' => true] + $cached;
        }

        // POWER publishes with a few days' lag, so the window ends 3 days ago.
        $end = today()->subDays(3);
        try {
            $response = Http::timeout(config('services.nasa_power.timeout'))
                ->connectTimeout(10)
                ->retry(3, fn (int $attempt) => 1000 * 2 ** ($attempt - 1), fn ($e) => $e instanceof ConnectionException, throw: false)
                ->get(config('services.nasa_power.url'), [
                    'parameters' => self::PARAMS,
                    'community' => 'AG',
                    'latitude' => round($lat, 2),
                    'longitude' => round($lng, 2),
                    'start' => $end->copy()->subDays($days - 1)->format('Ymd'),
                    'end' => $end->format('Ymd'),
                    'format' => 'JSON',
                ]);
        } catch (Throwable $e) {
            Log::warning('nasa_power.daily failed', ['error' => $e->getMessage()]);

            return null;
        }
        $params = $response->successful() ? $response->json('properties.parameter') : null;
        if (! is_array($params) || empty($params['T2M_MAX'])) {
            return null;
        }

        $out = [];
        foreach ($params['T2M_MAX'] as $date => $_) {
            $value = fn (string $p) => isset($params[$p][$date]) && $params[$p][$date] > -999 ? (float) $params[$p][$date] : null; // -999 = missing
            $out[(string) $date] = ['t_max' => $value('T2M_MAX'), 't_min' => $value('T2M_MIN'), 'rain_mm' => $value('PRECTOTCORR'), 'solar' => $value('ALLSKY_SFC_SW_DWN')];
        }
        $data = ['source' => 'nasa_power', 'days' => $out];
        Cache::put($key, $data, now()->addDays(7));

        return ['cached' => false] + $data;
    }

    /**
     * A small, explainable yield adjustment from recent heat stress: each 10% of days at or above
     * 35 °C takes 1% off, never more than 8%. 1.0 when there is no cached data (never calls out).
     */
    public function yieldFactor(float $lat, float $lng): float
    {
        try {
            $data = Cache::get($this->key($lat, $lng));
        } catch (Throwable) {
            return 1.0;
        }
        $temps = array_filter(array_column($data['days'] ?? [], 't_max'), fn ($t) => $t !== null);
        if (count($temps) < 30) {
            return 1.0;
        }
        $hotShare = count(array_filter($temps, fn ($t) => $t >= self::HEAT_STRESS_C)) / count($temps);

        return round(max(0.92, 1 - 0.1 * $hotShare), 3);
    }

    private function key(float $lat, float $lng): string
    {
        return sprintf('nasa-power:%.1f:%.1f', round($lat * 2) / 2, round($lng * 2) / 2);
    }
}
