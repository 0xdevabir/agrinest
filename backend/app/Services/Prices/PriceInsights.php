<?php

namespace App\Services\Prices;

use App\Models\MarketPrice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Turns stored prices into what a farmer needs: today's price per kg, the 7- and 30-day trend,
 * and an explainable sell/wait hint. Wholesale is preferred (it is what a farmer is paid);
 * retail is used when a source only has retail. All values are Tk per kg.
 */
class PriceInsights
{
    private const LABELS = ['chilli' => ['en' => 'Green chilli', 'bn' => 'কাঁচা মরিচ']];

    public function commodities(): array
    {
        return array_keys(config('agri.prices.aliases'));
    }

    public function label(string $commodity): array
    {
        $crop = config("agri.crops.$commodity");

        return $crop ? ['en' => $crop['en'], 'bn' => $crop['bn']] : (self::LABELS[$commodity] ?? ['en' => ucfirst($commodity), 'bn' => $commodity]);
    }

    public function summary(string $commodity, ?string $district = null): array
    {
        $scope = 'district';
        $series = $district ? $this->dailySeries($commodity, $district) : collect();
        if ($series->isEmpty()) {
            $scope = 'national';
            $series = $this->dailySeries($commodity, null);
        }

        $base = ['commodity' => $commodity, 'label' => $this->label($commodity), 'district' => $district, 'scope' => $scope, 'unit' => 'kg', 'currency' => 'BDT', 'disclaimer' => config('agri.prices.disclaimer')];

        if ($series->isEmpty()) {
            $reference = config("agri.crops.$commodity.price");

            return [
                'scope' => 'reference',
                'latest' => $reference ? ['price_per_kg' => (float) $reference, 'date' => null, 'kind' => 'reference'] : null,
                'trend' => ['d7_pct' => null, 'd30_pct' => null, 'mean30' => null, 'slope_per_day' => null],
                'series' => [],
                'last_updated' => null,
                'source' => 'reference',
                'sources' => [],
                'cached' => true,
                'stale' => true,
                'hint' => $this->unknownHint(),
            ] + $base;
        }

        $latest = $series->last();
        $mean30 = round($series->avg('price'), 2);
        $d7 = $this->changePct($series, 7);
        $d30 = $this->changePct($series, 30);
        $slope = $this->slope($series->slice(-7)->values());
        $liveSources = config('agri.prices.live_sources');
        $lastFetched = $series->max('fetched_at');
        $isLive = (bool) array_intersect($latest['sources'], $liveSources);
        $stale = $latest['date'] < today()->subHours(config('agri.prices.stale_after_hours'))->toDateString();

        return $base + [
            'latest' => ['price_per_kg' => $latest['price'], 'date' => $latest['date'], 'kind' => $latest['kind'], 'markets' => $latest['markets']],
            'trend' => ['d7_pct' => $d7, 'd30_pct' => $d30, 'mean30' => $mean30, 'slope_per_day' => $slope],
            'series' => $series->map(fn ($p) => ['date' => $p['date'], 'price_per_kg' => $p['price']])->values()->all(),
            'last_updated' => $lastFetched ? \Illuminate\Support\Carbon::parse($lastFetched)->toIso8601String() : null,
            'source' => $latest['sources'][0] ?? null,
            'sources' => $latest['sources'],
            // Cached: not from a live source, or the last live fetch is over a day old.
            'cached' => ! $isLive || ! $lastFetched || \Illuminate\Support\Carbon::parse($lastFetched)->lt(now()->subHours(26)),
            'stale' => $stale,
            'hint' => $this->hint($latest['price'], $mean30, $slope, $series->count(), $stale),
        ];
    }

    /**
     * Latest national per-kg price for each crop, used in place of config('agri.crops.*.price')
     * where the market shows a reference price. Cached for an hour; falls back to config.
     *
     * @return array<string, float>
     */
    public function referencePrices(): array
    {
        try {
            return Cache::remember('prices:reference:v1', now()->addHour(), function () {
                $out = [];
                foreach (array_keys(config('agri.crops')) as $crop) {
                    $series = $this->dailySeries($crop, null, 30);
                    // Only wholesale replaces the farm-gate reference: retail rice (চাল) is not paddy (ধান).
                    if ($series->isNotEmpty() && $series->last()['kind'] === 'wholesale') {
                        $out[$crop] = round($series->last()['price'], 2);
                    }
                }

                return $out;
            });
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * One price per day: the mean across markets of each row's mid price (wholesale first).
     *
     * @return Collection<int, array{date: string, price: float, kind: string, markets: int, sources: list<string>, fetched_at: mixed}>
     */
    public function dailySeries(string $commodity, ?string $district, int $days = 30): Collection
    {
        $units = config('agri.prices.units');
        $rows = MarketPrice::query()
            ->where('commodity', $commodity)
            ->when($district, fn ($q) => $q->whereRaw('lower(district) = ?', [mb_strtolower($district)]))
            ->where('price_date', '>=', $this->windowStart($commodity, $district, $days))
            ->orderBy('price_date')
            ->get(['price_date', 'wholesale_min', 'wholesale_max', 'retail_min', 'retail_max', 'unit', 'source', 'fetched_at']);

        // Use one price kind for the whole series so the trend is not a wholesale/retail mix.
        $kind = $rows->contains(fn ($r) => $r->wholesale_min !== null) ? 'wholesale' : 'retail';

        return $rows
            ->filter(fn ($r) => $r->{$kind.'_min'} !== null)
            ->groupBy(fn ($r) => $r->price_date->toDateString())
            ->map(function (Collection $day, string $date) use ($kind, $units) {
                $prices = $day->map(fn ($r) => (($r->{$kind.'_min'} + $r->{$kind.'_max'}) / 2) / ($units[$r->unit] ?? 1));

                return [
                    'date' => $date,
                    'price' => round($prices->avg(), 2),
                    'kind' => $kind,
                    'markets' => $day->count(),
                    'sources' => $day->pluck('source')->unique()->values()->all(),
                    'fetched_at' => $day->max('fetched_at'),
                ];
            })
            ->values();
    }

    /** The window ends at the newest row, so a feed that paused still shows its last month. */
    private function windowStart(string $commodity, ?string $district, int $days): string
    {
        $newest = MarketPrice::query()->where('commodity', $commodity)
            ->when($district, fn ($q) => $q->whereRaw('lower(district) = ?', [mb_strtolower($district)]))
            ->max('price_date');

        return \Illuminate\Support\Carbon::parse($newest ?? today())->subDays($days - 1)->toDateString();
    }

    private function changePct(Collection $series, int $days): ?float
    {
        $latest = $series->last();
        $cutoff = \Illuminate\Support\Carbon::parse($latest['date'])->subDays($days)->toDateString();
        // The newest point at or before the cutoff; else the oldest we have, if it is far enough back.
        $past = $series->filter(fn ($p) => $p['date'] <= $cutoff)->last()
            ?? ($series->count() > 1 && $series->first()['date'] <= \Illuminate\Support\Carbon::parse($latest['date'])->subDays(max(1, (int) floor($days / 2)))->toDateString() ? $series->first() : null);

        return $past && $past['price'] > 0 ? round(($latest['price'] - $past['price']) / $past['price'] * 100, 1) : null;
    }

    /** Least-squares slope in Tk/kg per day. */
    private function slope(Collection $points): ?float
    {
        if ($points->count() < 3) {
            return null;
        }
        $t0 = strtotime($points->first()['date']);
        $xs = $points->map(fn ($p) => (strtotime($p['date']) - $t0) / 86400)->all();
        $ys = $points->pluck('price')->all();
        $n = count($xs);
        $mx = array_sum($xs) / $n;
        $my = array_sum($ys) / $n;
        $num = $den = 0.0;
        foreach ($xs as $i => $x) {
            $num += ($x - $mx) * ($ys[$i] - $my);
            $den += ($x - $mx) ** 2;
        }

        return $den > 0 ? round($num / $den, 3) : null;
    }

    /**
     * The rule, so it can be explained in one sentence:
     *   sell  – today is more than band% above the 30-day mean;
     *   wait  – today is more than band% below the 30-day mean and prices are rising;
     *   hold  – anything else (no strong signal).
     */
    private function hint(float $price, float $mean, ?float $slope, int $points, bool $stale): array
    {
        $band = config('agri.prices.hint.band_pct');
        if ($points < config('agri.prices.hint.min_points') || $mean <= 0) {
            return $this->unknownHint();
        }
        $diff = round(($price - $mean) / $mean * 100, 1);
        $abs = abs($diff);
        $rising = $slope !== null && $slope > 0;
        $staleBn = $stale ? ' (তথ্য পুরোনো হতে পারে)' : '';
        $staleEn = $stale ? ' (data may be out of date)' : '';

        if ($diff >= $band) {
            return ['action' => 'sell', 'diff_from_mean_pct' => $diff,
                'bn' => "এখন বিক্রির ভালো সময় হতে পারে: আজকের দাম গত ৩০ দিনের গড়ের চেয়ে {$abs}% বেশি।".$staleBn,
                'en' => "Could be a good time to sell: today's price is {$abs}% above the 30-day average.".$staleEn];
        }
        if ($diff <= -$band && $rising) {
            return ['action' => 'wait', 'diff_from_mean_pct' => $diff,
                'bn' => "সম্ভব হলে কিছুদিন অপেক্ষা করুন: দাম গড়ের চেয়ে {$abs}% কম, তবে গত সপ্তাহে বাড়ছে।".$staleBn,
                'en' => "If you can store it, consider waiting: the price is {$abs}% below average but rose over the last week.".$staleEn];
        }

        return ['action' => 'hold', 'diff_from_mean_pct' => $diff,
            'bn' => 'দাম স্বাভাবিক সীমায় আছে (গড়ের '.($diff >= 0 ? "{$abs}% বেশি" : "{$abs}% কম").')। আপনার প্রয়োজন অনুযায়ী সিদ্ধান্ত নিন।'.$staleBn,
            'en' => 'Prices are in their usual range ('.$abs.'% '.($diff >= 0 ? 'above' : 'below').' average). Decide by your own needs.'.$staleEn];
    }

    private function unknownHint(): array
    {
        return ['action' => 'unknown', 'diff_from_mean_pct' => null,
            'bn' => 'পরামর্শ দেওয়ার মতো যথেষ্ট দামের তথ্য নেই।',
            'en' => 'Not enough price data for a hint yet.'];
    }
}
