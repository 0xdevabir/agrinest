<?php

namespace App\Services\Disaster;

use App\Models\DisasterEvent;
use App\Models\Field;
use App\Services\Agronomy;

/**
 * Turns the hourly weather risk (fields.weather_risk, set by WeatherSync) into suggested events.
 * A district is suggested when enough of its fields are at high risk. A suggestion notifies nobody:
 * an officer or admin confirms it (POST /api/disasters/{id}/activate) before farmers are told.
 */
class DisasterSuggester
{
    public function __construct(private Agronomy $agronomy) {}

    /**
     * Districts that currently qualify, with the upazilas and weather signals behind them.
     *
     * @return list<array{district: string, type: string, high_risk_fields: int, fields: int, upazilas: list<string>, alerts: array<string, int>}>
     */
    public function candidates(?string $onlyDistrict = null): array
    {
        $totals = Field::query()->whereNotNull('district')
            ->when($onlyDistrict, fn ($q) => $q->where('district', $onlyDistrict))
            ->selectRaw('district, COUNT(*) as n')->groupBy('district')->pluck('n', 'district');

        $hits = [];
        Field::query()->where('weather_risk', 'high')->whereNotNull('district')
            ->when($onlyDistrict, fn ($q) => $q->where('district', $onlyDistrict))
            ->select('id', 'district', 'upazila', 'weather')
            ->chunkById(500, function ($fields) use (&$hits) {
                foreach ($fields as $f) {
                    $hit = &$hits[$f->district];
                    $hit ??= ['n' => 0, 'upazilas' => [], 'alerts' => []];
                    $hit['n']++;
                    if ($f->upazila) {
                        $hit['upazilas'][$f->upazila] = true;
                    }
                    foreach ($this->agronomy->assessWeather($f->weather)['alerts'] as $alert) {
                        if ($alert['level'] === 'high') {
                            $hit['alerts'][$alert['code']] = ($hit['alerts'][$alert['code']] ?? 0) + 1;
                        }
                    }
                    unset($hit);
                }
            });

        $minFields = (int) config('disaster.suggest.min_high_risk_fields');
        $minShare = (float) config('disaster.suggest.min_high_risk_share');
        $out = [];
        foreach ($hits as $district => $hit) {
            $total = (int) ($totals[$district] ?? $hit['n']);
            // Many fields, or a large share of a small district (but never one lone field).
            if ($hit['n'] < $minFields && ($hit['n'] < 2 || $hit['n'] / max(1, $total) < $minShare)) {
                continue;
            }
            $out[] = [
                'district' => $district,
                'type' => $this->typeFor($hit['alerts']),
                'high_risk_fields' => $hit['n'],
                'fields' => $total,
                'upazilas' => array_keys($hit['upazilas']),
                'alerts' => $hit['alerts'],
            ];
        }

        return $out;
    }

    /**
     * Stores new suggestions; a district that already has an open (suggested or active) event is skipped.
     *
     * @return list<DisasterEvent>
     */
    public function suggest(): array
    {
        $created = [];
        $open = DisasterEvent::whereIn('status', ['suggested', 'active'])->get(['id', 'districts'])
            ->flatMap(fn ($e) => $e->districts ?? [])->unique()->all();

        foreach ($this->candidates() as $c) {
            if (in_array($c['district'], $open, true)) {
                continue;
            }
            $label = config("disaster.types.{$c['type']}");
            $created[] = DisasterEvent::create([
                'type' => $c['type'],
                'name' => "{$c['district']}: {$label['bn']} ঝুঁকি ({$label['en']} risk)",
                'districts' => [$c['district']],
                'upazilas' => [],
                'starts_on' => today(),
                'ends_on' => today()->addDays(5),
                'status' => 'suggested',
                'source' => 'weather',
                'signal' => $c,
            ]);
        }

        return $created;
    }

    private function typeFor(array $alerts): string
    {
        foreach (config('disaster.suggest.alert_types') as $code => $type) {
            if (! empty($alerts[$code])) {
                return $type;
            }
        }

        return 'flood';
    }
}
