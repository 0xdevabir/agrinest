<?php

namespace App\Services;

use App\Models\Field;
use App\Models\NdviObservation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sentinel-2 NDVI per field from the Copernicus Data Space Statistical API (10-day means over the
 * last 60 days). Results are stored in ndvi_observations and refreshed at most once a day; when the
 * API fails the stored rows are returned with cached=true. Without COPERNICUS_CLIENT_ID/SECRET it
 * reports configured=false and never calls out.
 */
class NdviClient
{
    private const EVALSCRIPT = <<<'JS'
//VERSION=3
function setup() {
  return { input: [{ bands: ["B04", "B08", "SCL", "dataMask"] }],
           output: [{ id: "ndvi", bands: 1, sampleType: "FLOAT32" }, { id: "dataMask", bands: 1 }] };
}
function evaluatePixel(s) {
  // Drop cloud, cloud shadow and snow pixels (scene classification 3, 8, 9, 10, 11).
  const clear = [3, 8, 9, 10, 11].indexOf(s.SCL) === -1;
  return { ndvi: [(s.B08 - s.B04) / (s.B08 + s.B04)], dataMask: [s.dataMask && clear ? 1 : 0] };
}
JS;

    public function configured(): bool
    {
        return (bool) config('services.copernicus.client_id') && (bool) config('services.copernicus.client_secret');
    }

    /** @return array{configured: bool, source: string, cached: bool, observations: list<array<string, mixed>>} */
    public function forField(Field $field): array
    {
        if (! $this->configured()) {
            return ['configured' => false, 'source' => 'copernicus_s2l2a', 'cached' => false, 'observations' => []];
        }

        $stored = fn () => NdviObservation::where('field_id', $field->id)->where('date_to', '>=', today()->subDays(60))
            ->orderBy('date_from')->get(['date_from', 'date_to', 'mean', 'min', 'max', 'stdev', 'sample_count', 'fetched_at'])
            ->map(fn ($o) => ['from' => $o->date_from->toDateString(), 'to' => $o->date_to->toDateString(), 'mean' => $o->mean, 'min' => $o->min, 'max' => $o->max, 'stdev' => $o->stdev, 'samples' => $o->sample_count])
            ->all();

        $fresh = NdviObservation::where('field_id', $field->id)->where('fetched_at', '>=', now()->subDay())->exists();
        $cached = $fresh || ! $this->refresh($field);

        return ['configured' => true, 'source' => 'copernicus_s2l2a', 'cached' => $cached, 'observations' => $stored()];
    }

    /** Fetch and store the last 60 days. False on any failure (the caller serves what is stored). */
    public function refresh(Field $field): bool
    {
        if (! $field->boundary) {
            return false;
        }
        try {
            $token = $this->token();
            if (! $token) {
                return false;
            }
            $response = Http::withToken($token)
                ->timeout(config('services.copernicus.timeout'))
                ->connectTimeout(10)
                ->retry(3, fn (int $attempt) => 1000 * 2 ** ($attempt - 1), fn ($e) => $e instanceof ConnectionException, throw: false)
                ->post(config('services.copernicus.stats_url'), [
                    'input' => [
                        'bounds' => ['geometry' => $field->boundary, 'properties' => ['crs' => 'http://www.opengis.net/def/crs/OGC/1.3/CRS84']],
                        'data' => [['type' => 'sentinel-2-l2a', 'dataFilter' => ['maxCloudCoverage' => 60]]],
                    ],
                    'aggregation' => [
                        'timeRange' => ['from' => today()->subDays(60)->format('Y-m-d\T00:00:00\Z'), 'to' => today()->format('Y-m-d\T23:59:59\Z')],
                        'aggregationInterval' => ['of' => 'P10D'],
                        'evalscript' => self::EVALSCRIPT,
                        'resx' => 0.0001, // ~10 m in degrees
                        'resy' => 0.0001,
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('ndvi.refresh failed', ['field' => $field->id, 'error' => $e->getMessage()]);

            return false;
        }
        if (! $response->successful()) {
            Log::warning('ndvi.refresh failed', ['field' => $field->id, 'status' => $response->status()]);

            return false;
        }

        $now = now();
        $rows = [];
        foreach ($response->json('data', []) as $interval) {
            $stats = $interval['outputs']['ndvi']['bands']['B0']['stats'] ?? null;
            if (! $stats || ! isset($stats['mean']) || ! is_numeric($stats['mean']) || ($stats['sampleCount'] ?? 0) <= ($stats['noDataCount'] ?? 0)) {
                continue; // fully clouded interval
            }
            $rows[] = [
                'field_id' => $field->id,
                'date_from' => substr($interval['interval']['from'], 0, 10),
                'date_to' => substr($interval['interval']['to'], 0, 10),
                'mean' => round($stats['mean'], 4),
                'min' => round($stats['min'] ?? $stats['mean'], 4),
                'max' => round($stats['max'] ?? $stats['mean'], 4),
                'stdev' => isset($stats['stDev']) ? round($stats['stDev'], 4) : null,
                'sample_count' => (int) (($stats['sampleCount'] ?? 0) - ($stats['noDataCount'] ?? 0)),
                'source' => 'copernicus_s2l2a',
                'fetched_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows) {
            NdviObservation::upsert($rows, ['field_id', 'date_from', 'date_to', 'source'], ['mean', 'min', 'max', 'stdev', 'sample_count', 'fetched_at', 'updated_at']);
        } else {
            // Mark the attempt so a fully clouded field is not re-queried on every page view.
            NdviObservation::where('field_id', $field->id)->update(['fetched_at' => $now]);
        }

        return true;
    }

    private function token(): ?string
    {
        return Cache::get('copernicus:token') ?? (function () {
            $response = Http::asForm()->timeout(15)->connectTimeout(5)
                ->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->post(config('services.copernicus.token_url'), [
                    'grant_type' => 'client_credentials',
                    'client_id' => config('services.copernicus.client_id'),
                    'client_secret' => config('services.copernicus.client_secret'),
                ]);
            $token = $response->successful() ? $response->json('access_token') : null;
            if ($token) {
                Cache::put('copernicus:token', $token, max(60, (int) $response->json('expires_in', 300) - 60));
            }

            return $token;
        })();
    }
}
