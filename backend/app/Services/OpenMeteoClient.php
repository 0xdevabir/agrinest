<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Open-Meteo forecast (free, no key), used when Atlas is down. Returns the same shape as
 * AtlasClient::forecast() so Agronomy::assessWeather() and the UI need no changes.
 */
class OpenMeteoClient
{
    /** WMO weather codes → short English condition, in the style Atlas uses. */
    private const CONDITIONS = [
        0 => 'Clear', 1 => 'Mostly clear', 2 => 'Partly cloudy', 3 => 'Cloudy', 45 => 'Fog', 48 => 'Fog',
        51 => 'Drizzle', 53 => 'Drizzle', 55 => 'Drizzle', 56 => 'Drizzle', 57 => 'Drizzle',
        61 => 'Rain', 63 => 'Rain', 65 => 'Heavy rain', 66 => 'Rain', 67 => 'Heavy rain',
        80 => 'Showers', 81 => 'Showers', 82 => 'Heavy showers', 95 => 'Thunderstorm', 96 => 'Thunderstorm', 99 => 'Thunderstorm',
    ];

    public function forecast(float $lat, float $lng): ?array
    {
        $key = sprintf('open-meteo:forecast:%.2f:%.2f', $lat, $lng);
        if ($cached = Cache::get($key)) {
            return $cached;
        }

        try {
            $response = Http::baseUrl(config('services.open_meteo.url'))
                ->timeout(config('services.open_meteo.timeout'))
                ->connectTimeout(5)
                ->retry(3, fn (int $attempt) => 300 * 2 ** ($attempt - 1), fn ($e) => $e instanceof ConnectionException, throw: false)
                ->get('/forecast', [
                    'latitude' => round($lat, 3),
                    'longitude' => round($lng, 3),
                    'current' => 'temperature_2m,relative_humidity_2m,precipitation_probability,weather_code,wind_speed_10m',
                    'daily' => 'weather_code,temperature_2m_max,relative_humidity_2m_mean,precipitation_probability_max,wind_speed_10m_max',
                    'timezone' => 'Asia/Dhaka',
                    'forecast_days' => 7,
                ]);
        } catch (Throwable $e) {
            Log::warning('open_meteo.forecast failed', ['error' => $e->getMessage()]);

            return null;
        }
        $daily = $response->successful() ? $response->json('daily') : null;
        if (! is_array($daily) || empty($daily['time'])) {
            return null;
        }

        $current = $response->json('current') ?? [];
        $weather = [
            'place' => null,
            'current' => [
                'condition' => self::CONDITIONS[$current['weather_code'] ?? -1] ?? null,
                'temp_c' => $current['temperature_2m'] ?? null,
                'humidity' => $current['relative_humidity_2m'] ?? null,
                'rain_chance' => $current['precipitation_probability'] ?? null,
                'wind_kph' => $current['wind_speed_10m'] ?? null,
                'icon' => null,
            ],
            'daily' => array_map(fn (int $i) => [
                'day' => Carbon::parse($daily['time'][$i])->format('l'),
                'condition' => self::CONDITIONS[$daily['weather_code'][$i] ?? -1] ?? null,
                'high_c' => $daily['temperature_2m_max'][$i] ?? null,
                'humidity' => $daily['relative_humidity_2m_mean'][$i] ?? null,
                'rain_chance' => $daily['precipitation_probability_max'][$i] ?? null,
                'wind_kph' => $daily['wind_speed_10m_max'][$i] ?? null,
                'icon' => null,
            ], array_keys($daily['time'])),
            'source' => 'open_meteo',
        ];
        Cache::put($key, $weather, now()->addMinutes(30));

        return $weather;
    }
}
