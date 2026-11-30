<?php

namespace App\Services\Outbreak;

use App\Models\CropCycle;
use App\Models\Field;
use App\Services\Geo;

/**
 * The agronomy layer: how favourable the coming days' weather is for each tracked disease.
 *
 * Every rule in config('outbreak.diseases.*.rules') scores one forecast day 0–1 (1 inside the
 * band, fading linearly to 0 over config('outbreak.soft') outside it). A day's favourability is
 * the weighted mean of its rules; the outlook is the mean over the next N days. Each rule's mean
 * score is kept so the explanation can name exactly which conditions are met.
 */
class DiseaseWeather
{
    /**
     * Scores one field's stored forecast snapshot for one disease, or null without a forecast.
     *
     * @return null|array{fav: float, days: list<array{day: string|null, fav: float}>, rules: list<array{en: string, bn: string, score: float}>, cached: bool}
     */
    public function score(?array $weather, array $disease, ?int $days = null): ?array
    {
        $days ??= (int) config('outbreak.risk.forecast_days', 5);
        $daily = array_slice(is_array($weather['daily'] ?? null) ? $weather['daily'] : [], 0, $days);
        if (! $daily) {
            return null;
        }

        $rules = $disease['rules'] ?? [];
        $ruleTotals = array_fill(0, count($rules), ['sum' => 0.0, 'n' => 0]);
        $dayScores = [];
        foreach ($daily as $d) {
            $num = 0.0;
            $den = 0.0;
            foreach ($rules as $r => $rule) {
                $value = $this->factor($d, $rule['factor']);
                if ($value === null) {
                    continue;
                }
                $s = $this->ruleScore($value, $rule);
                $num += $s * $rule['weight'];
                $den += $rule['weight'];
                $ruleTotals[$r]['sum'] += $s;
                $ruleTotals[$r]['n']++;
            }
            if ($den > 0) {
                $dayScores[] = ['day' => $d['day'] ?? null, 'fav' => round($num / $den, 3)];
            }
        }
        if (! $dayScores) {
            return null;
        }

        return [
            'fav' => round(array_sum(array_column($dayScores, 'fav')) / count($dayScores), 3),
            'days' => $dayScores,
            'rules' => array_values(array_filter(array_map(fn ($rule, $t) => $t['n'] ? ['en' => $rule['en'], 'bn' => $rule['bn'], 'score' => round($t['sum'] / $t['n'], 3)] : null, $rules, $ruleTotals))),
            'cached' => ! empty($weather['cached']),
        ];
    }

    /** 1 inside [min, max], fading linearly to 0 over the factor's soft margin outside it. */
    public function ruleScore(float $value, array $rule): float
    {
        $soft = (float) ($rule['soft'] ?? config('outbreak.soft.'.$rule['factor'], 5)) ?: 1.0;
        $gap = 0.0;
        if (isset($rule['min']) && $value < $rule['min']) {
            $gap = $rule['min'] - $value;
        } elseif (isset($rule['max']) && $value > $rule['max']) {
            $gap = $value - $rule['max'];
        }

        return max(0.0, 1.0 - $gap / $soft);
    }

    private function factor(array $day, string $factor): ?float
    {
        $high = isset($day['high_c']) && is_numeric($day['high_c']) ? (float) $day['high_c'] : null;
        $value = match ($factor) {
            'temp' => $high,
            // Forecasts here carry the day's high only; night ≈ high minus the usual diurnal range.
            'night_temp' => isset($day['low_c']) && is_numeric($day['low_c']) ? (float) $day['low_c'] : ($high === null ? null : $high - (float) config('outbreak.risk.diurnal_range_c', 8)),
            default => $day[$factor] ?? null,
        };

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Every district's outlook in one pass over the land: its centre (mean field centroid), the
     * crops growing there, and per disease the mean favourability over fields with a forecast.
     *
     * @return array<string, array{lat: float, lng: float, fields: int, crops: array<string, int>, diseases: array<string, array>}>
     */
    public function districts(): array
    {
        $diseases = config('outbreak.diseases', []);
        $acc = [];

        Field::query()->whereNotNull('district')->select(['id', 'district', 'lat', 'lng', 'weather'])
            ->chunkById(500, function ($fields) use (&$acc, $diseases) {
                foreach ($fields as $f) {
                    $d = &$acc[$f->district];
                    $d ??= ['lat' => 0.0, 'lng' => 0.0, 'fields' => 0, 'crops' => [], 'sum' => []];
                    $d['lat'] += $f->lat;
                    $d['lng'] += $f->lng;
                    $d['fields']++;
                    foreach ($diseases as $id => $disease) {
                        $s = $this->score($f->weather, $disease);
                        if (! $s) {
                            continue;
                        }
                        $x = &$d['sum'][$id];
                        $x ??= ['fav' => 0.0, 'n' => 0, 'days' => [], 'rules' => [], 'cached' => false];
                        $x['fav'] += $s['fav'];
                        $x['n']++;
                        $x['cached'] = $x['cached'] || $s['cached'];
                        foreach ($s['days'] as $i => $day) {
                            $x['days'][$i] ??= ['day' => $day['day'], 'fav' => 0.0, 'n' => 0];
                            $x['days'][$i]['fav'] += $day['fav'];
                            $x['days'][$i]['n']++;
                        }
                        foreach ($s['rules'] as $i => $rule) {
                            $x['rules'][$i] ??= $rule + ['n' => 0, 'total' => 0.0];
                            $x['rules'][$i]['total'] += $rule['score'];
                            $x['rules'][$i]['n']++;
                        }
                        unset($x);
                    }
                    unset($d);
                }
            });

        CropCycle::query()->where('crop_cycles.status', 'active')
            ->join('fields', 'fields.id', '=', 'crop_cycles.field_id')
            ->whereNotNull('fields.district')
            ->selectRaw('fields.district as district, crop_cycles.crop as crop, COUNT(*) as n')
            ->groupBy('fields.district', 'crop_cycles.crop')->get()
            ->each(function ($row) use (&$acc) {
                if (isset($acc[$row->district])) {
                    $acc[$row->district]['crops'][$row->crop] = (int) $row->n;
                }
            });

        $out = [];
        foreach ($acc as $district => $d) {
            $out[$district] = [
                'lat' => $d['lat'] / $d['fields'],
                'lng' => $d['lng'] / $d['fields'],
                'fields' => $d['fields'],
                'crops' => $d['crops'],
                'diseases' => array_map(fn ($x) => [
                    'fav' => round($x['fav'] / $x['n'], 3),
                    'fields' => $x['n'],
                    'cached' => $x['cached'],
                    'days' => array_map(fn ($day) => ['day' => $day['day'], 'fav' => round($day['fav'] / $day['n'], 3)], array_values($x['days'])),
                    'rules' => array_map(fn ($r) => ['en' => $r['en'], 'bn' => $r['bn'], 'score' => round($r['total'] / $r['n'], 3)], array_values($x['rules'])),
                ], $d['sum']),
            ];
        }

        return $out;
    }

    /** A field's centroid from its GeoJSON boundary (Geo::center), falling back to the stored point. */
    public static function centroid(Field $field): array
    {
        $ring = $field->boundary['coordinates'][0] ?? null;
        if (is_array($ring) && count($ring) >= 3) {
            if ($ring[0] == end($ring)) {
                array_pop($ring);
            }
            if (count($ring) >= 3) {
                return Geo::center($ring);
            }
        }

        return [(float) $field->lat, (float) $field->lng];
    }
}
