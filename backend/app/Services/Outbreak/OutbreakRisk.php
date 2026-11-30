<?php

namespace App\Services\Outbreak;

use App\Models\Outbreak;
use App\Support\Bangla;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Risk = proximity to an outbreak × how favourable the coming days' weather is for that disease.
 *
 * Proximity is 1 inside an outbreak's district and fades to 0 over `risk.influence_km` beyond the
 * outbreak's edge, never below `risk.background_proximity` (weather alone is a small risk).
 * Favourability comes from DiseaseWeather over the fields' stored forecasts; when a district has no
 * forecast, the neutral `risk.default_favourability` is used and the explanation says so.
 */
class OutbreakRisk
{
    public function __construct(private DiseaseWeather $weather) {}

    /** Detection calls this after every run so cached forecasts never outlive the outbreaks they used. */
    public static function bump(): void
    {
        Cache::forever('outbreak:version', (string) Str::uuid());
    }

    private function key(string $what): string
    {
        return 'outbreak:'.$what.':'.Cache::get('outbreak:version', '0');
    }

    /** District outlook (centres, crops, favourability), cached for a few minutes. */
    public function outlook(): array
    {
        return Cache::remember($this->key('outlook'), now()->addMinutes((int) config('outbreak.risk.cache_minutes', 10)), fn () => $this->weather->districts());
    }

    /** Re-scores every active outbreak in place (no audit: this is a refresh, not a decision). */
    public function refreshOutbreaks(): void
    {
        $outlook = $this->outlook();
        $minCases = (float) config('outbreak.cluster.min_cases', 3);
        foreach (Outbreak::active()->get() as $o) {
            $disease = config("outbreak.diseases.{$o->disease}");
            if (! $disease) {
                continue;
            }
            $w = $outlook[$o->district]['diseases'][$o->disease] ?? null;
            $fav = $w['fav'] ?? (float) config('outbreak.risk.default_favourability', 0.5);
            $proximity = 0.6 + 0.4 * min(1.0, $o->weighted_cases / max(1.0, 2 * $minCases));
            $risk = round($proximity * $fav, 3);
            $level = $this->level($risk);
            $why = $this->why($disease, $w, ['inside' => true, 'cases' => $o->case_count, 'verified' => $o->verified_count]);
            $o->forceFill([
                'favourability' => $fav,
                'risk_score' => $risk,
                'risk_level' => $level === 'none' ? 'low' : $level, // a confirmed outbreak is never "no risk"
                'why_bn' => $why['bn'],
                'why_en' => $why['en'],
                'weather_cached' => (bool) ($w['cached'] ?? false),
            ])->saveQuietly();
        }
    }

    /**
     * The 5-day district forecast: one row per district with fields, highest risk first, each with its
     * top disease, daily risk, the explanation, and every tracked disease's own score.
     *
     * @return list<array<string, mixed>>
     */
    public function forecast(?string $district = null): array
    {
        $rows = Cache::remember($this->key('risk'), now()->addMinutes((int) config('outbreak.risk.cache_minutes', 10)), fn () => $this->compute());

        return $district ? array_values(array_filter($rows, fn ($r) => $r['district'] === $district)) : $rows;
    }

    private function compute(): array
    {
        $outlook = $this->outlook();
        $outbreaks = Outbreak::active()->get(['id', 'disease', 'district', 'center_lat', 'center_lng', 'radius_km', 'case_count', 'verified_count']);
        $diseases = config('outbreak.diseases', []);
        $influence = (float) config('outbreak.risk.influence_km', 40);
        $floor = (float) config('outbreak.risk.background_proximity', 0.15);
        $default = (float) config('outbreak.risk.default_favourability', 0.5);

        $rows = [];
        foreach ($outlook as $district => $d) {
            $here = $outbreaks->where('district', $district);
            $perDisease = [];
            foreach ($diseases as $id => $disease) {
                $mine = $outbreaks->where('disease', $id);
                $grown = ($d['crops'][$disease['crop']] ?? 0) > 0;
                if (! $grown && $here->where('disease', $id)->isEmpty()) {
                    continue; // nothing to infect here
                }
                [$proximity, $near] = $this->proximity($district, $d, $mine, $influence, $floor);
                $w = $d['diseases'][$id] ?? null;
                $fav = $w['fav'] ?? $default;
                $days = $w['days'] ?? [];
                $local = $here->where('disease', $id);
                $why = $this->why($disease, $w, $local->isNotEmpty()
                    ? ['inside' => true, 'cases' => $local->sum('case_count'), 'verified' => $local->sum('verified_count')]
                    : ($near ? ['inside' => false, 'km' => $near] : null));
                $perDisease[] = [
                    'disease' => $id,
                    'disease_bn' => $disease['bn'],
                    'disease_en' => $disease['en'],
                    'crop' => $disease['crop'],
                    'risk' => round($proximity * $fav, 3),
                    'level' => $this->level($proximity * $fav),
                    'favourability' => round($fav, 3),
                    'proximity' => round($proximity, 3),
                    'has_forecast' => $w !== null,
                    'weather_cached' => (bool) ($w['cached'] ?? false),
                    'days' => array_map(fn ($day) => ['day' => $day['day'], 'risk' => round($proximity * $day['fav'], 3), 'level' => $this->level($proximity * $day['fav'])], $days),
                    'why_bn' => $why['bn'],
                    'why_en' => $why['en'],
                ];
            }
            if (! $perDisease) {
                continue;
            }
            usort($perDisease, fn ($a, $b) => $b['risk'] <=> $a['risk']);
            $top = $perDisease[0];
            $rows[] = [
                'district' => $district,
                'district_bn' => Bangla::district($district),
                'risk' => $top['risk'],
                'level' => $top['level'],
                'disease' => $top['disease'],
                'disease_bn' => $top['disease_bn'],
                'disease_en' => $top['disease_en'],
                'crop' => $top['crop'],
                'favourability' => $top['favourability'],
                'proximity' => $top['proximity'],
                'outbreaks' => $here->count(),
                'cases' => (int) $here->sum('case_count'),
                'verified' => (int) $here->sum('verified_count'),
                'has_forecast' => $top['has_forecast'],
                'weather_cached' => collect($perDisease)->contains('weather_cached', true),
                'days' => $top['days'],
                'why_bn' => $top['why_bn'],
                'why_en' => $top['why_en'],
                'diseases' => array_map(fn ($x) => array_diff_key($x, ['days' => 1]), $perDisease),
            ];
        }
        usort($rows, fn ($a, $b) => [$b['risk'], $b['cases']] <=> [$a['risk'], $a['cases']]);

        return $rows;
    }

    /** @return array{0: float, 1: float|null} proximity, and the km to the nearest outbreak's edge when outside one */
    private function proximity(string $district, array $d, Collection $outbreaks, float $influence, float $floor): array
    {
        $best = $floor;
        $nearKm = null;
        foreach ($outbreaks as $o) {
            if ($o->district === $district) {
                return [1.0, null];
            }
            $gap = max(0.0, SpaceTimeClusterer::km($d['lat'], $d['lng'], $o->center_lat, $o->center_lng) - $o->radius_km);
            $p = max(0.0, 1.0 - $gap / max(1.0, $influence));
            if ($p > $best) {
                $best = $p;
                $nearKm = $gap;
            }
        }

        return [$best, $nearKm === null ? null : round($nearKm, 1)];
    }

    public function level(float $risk): string
    {
        $levels = config('outbreak.risk.levels');
        foreach (['high', 'medium', 'low'] as $level) {
            if ($risk >= $levels[$level]) {
                return $level;
            }
        }

        return 'none';
    }

    /**
     * Plain-language reason for a score, Bangla and English.
     *
     * @param  array|null  $w  DiseaseWeather outlook for the place (null = no forecast)
     * @param  array|null  $outbreak  ['inside' => true, 'cases', 'verified'] | ['inside' => false, 'km'] | null
     * @return array{bn: string, en: string}
     */
    public function why(array $disease, ?array $w, ?array $outbreak): array
    {
        $bn = [];
        $en = [];
        if ($outbreak && $outbreak['inside']) {
            $bn[] = "এই এলাকায় {$disease['bn']}-এর ".Bangla::digits($outbreak['cases']).'টি ঘটনা শনাক্ত ('.Bangla::digits($outbreak['verified']).'টি কৃষি কর্মকর্তা নিশ্চিত করেছেন)';
            $en[] = "{$outbreak['cases']} cases of {$disease['en']} detected here ({$outbreak['verified']} confirmed by an officer)";
        } elseif ($outbreak) {
            $km = (int) max(1, round($outbreak['km']));
            $bn[] = 'প্রায় '.Bangla::digits($km)." কিমি দূরে {$disease['bn']}-এর প্রাদুর্ভাব";
            $en[] = "{$disease['en']} outbreak about {$km} km away";
        } else {
            $bn[] = 'কাছাকাছি কোনো প্রাদুর্ভাব নেই';
            $en[] = 'no outbreak nearby';
        }

        $days = (int) config('outbreak.risk.forecast_days', 5);
        if ($w === null) {
            $bn[] = 'আবহাওয়ার পূর্বাভাস পাওয়া যায়নি, মাঝামাঝি ঝুঁকি ধরা হয়েছে';
            $en[] = 'no weather forecast, a neutral value is assumed';
        } else {
            $met = array_values(array_filter($w['rules'] ?? [], fn ($r) => $r['score'] >= 0.6));
            if ($met) {
                $bn[] = 'আগামী '.Bangla::digits($days).' দিনের আবহাওয়া রোগের অনুকূল: '.implode(', ', array_column($met, 'bn'));
                $en[] = "the next {$days} days favour it: ".implode(', ', array_column($met, 'en'));
            } else {
                $bn[] = 'আগামী '.Bangla::digits($days).' দিনের আবহাওয়া রোগের তেমন অনুকূল নয়';
                $en[] = "the next {$days} days' weather does not favour it much";
            }
            if (! empty($w['cached'])) {
                $bn[] = 'আবহাওয়ার তথ্য ক্যাশ থেকে';
                $en[] = 'weather from cache';
            }
        }

        return ['bn' => implode('। ', $bn).'।', 'en' => ucfirst(implode('. ', $en)).'.'];
    }
}
