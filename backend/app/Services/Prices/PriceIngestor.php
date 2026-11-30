<?php

namespace App\Services\Prices;

use App\Models\MarketPrice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Validates raw price rows from any source and upserts the good ones into market_prices.
 * Bad rows are skipped and counted, never fatal.
 */
class PriceIngestor
{
    private const MAX_PRICE_PER_KG = 5000; // anything above this per kg is a typo or a unit mix-up

    /** @return array{read: int, stored: int, skipped: int, reasons: array<string, int>} */
    public function ingest(iterable $rows, string $source): array
    {
        $counts = ['read' => 0, 'stored' => 0, 'skipped' => 0, 'reasons' => []];
        $batch = [];
        $now = now();

        foreach ($rows as $raw) {
            $counts['read']++;
            $row = $this->normalise((array) $raw, $source, $reason);
            if (! $row) {
                $counts['skipped']++;
                $counts['reasons'][$reason] = ($counts['reasons'][$reason] ?? 0) + 1;

                continue;
            }
            $key = implode('|', [$row['commodity'], $row['variety'], $row['district'], $row['market'], $row['price_date'], $row['source']]);
            $batch[$key] = $row + ['fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            if (count($batch) >= 500) {
                $counts['stored'] += $this->flush($batch);
                $batch = [];
            }
        }
        $counts['stored'] += $this->flush($batch);

        return $counts;
    }

    private function flush(array $batch): int
    {
        if (! $batch) {
            return 0;
        }
        try {
            MarketPrice::upsert(
                array_values($batch),
                ['commodity', 'variety', 'district', 'market', 'price_date', 'source'],
                ['wholesale_min', 'wholesale_max', 'retail_min', 'retail_max', 'unit', 'fetched_at', 'updated_at'],
            );

            return count($batch);
        } catch (Throwable $e) {
            Log::error('prices.ingest: batch failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }

    /** A clean row, or null with $reason set. */
    public function normalise(array $raw, string $source, ?string &$reason = null): ?array
    {
        $commodity = $this->commodity($raw['variety'] ?? null) ?? $this->commodity($raw['commodity'] ?? null) ?? $this->commodity($raw['group'] ?? null);
        if (! $commodity) {
            $reason = 'unknown_commodity';

            return null;
        }

        try {
            $date = Carbon::parse(self::latinDigits((string) ($raw['price_date'] ?? '')))->startOfDay();
        } catch (Throwable) {
            $reason = 'bad_date';

            return null;
        }
        if ($date->isFuture() || $date->lt(today()->subYears(30))) {
            $reason = 'bad_date';

            return null;
        }

        $district = Str::of((string) ($raw['district'] ?? ''))->trim()->title()->limit(80, '')->toString();
        if ($district === '') {
            $reason = 'no_district';

            return null;
        }

        $unit = $this->unit($raw['unit'] ?? null);
        if (! $unit) {
            $reason = 'unknown_unit';

            return null;
        }
        $perKg = config('agri.prices.units')[$unit];

        $prices = [];
        foreach (['wholesale', 'retail'] as $kind) {
            $min = self::number($raw[$kind.'_min'] ?? null);
            $max = self::number($raw[$kind.'_max'] ?? null);
            $min ??= $max;
            $max ??= $min;
            if ($min !== null && $min > $max) {
                [$min, $max] = [$max, $min];
            }
            foreach ([$min, $max] as $v) {
                if ($v !== null && ($v <= 0 || $v / $perKg > self::MAX_PRICE_PER_KG)) {
                    $reason = 'price_out_of_range';

                    return null;
                }
            }
            $prices[$kind.'_min'] = $min;
            $prices[$kind.'_max'] = $max;
        }
        if ($prices['wholesale_min'] === null && $prices['retail_min'] === null) {
            $reason = 'no_price';

            return null;
        }

        return [
            'commodity' => $commodity,
            'variety' => Str::limit(trim((string) ($raw['variety'] ?? '')), 120, ''),
            'district' => $district,
            'market' => Str::limit(trim((string) ($raw['market'] ?? '')), 120, ''),
            'unit' => $unit,
            'price_date' => $date->toDateString(),
            'source' => Str::limit($source, 40, ''),
        ] + $prices;
    }

    /** Our crop id for a Bangla or English name; the longest matching alias wins. */
    public function commodity(?string $name): ?string
    {
        $name = mb_strtolower(trim((string) $name));
        if ($name === '') {
            return null;
        }
        $aliases = config('agri.prices.aliases');
        foreach (config('agri.prices.exclude', []) as $other) {
            if (str_contains($name, mb_strtolower($other))) {
                return null;
            }
        }
        if (isset($aliases[$name])) {
            return $name;
        }
        $best = null;
        $bestLength = 0;
        foreach ($aliases as $id => $names) {
            foreach ($names as $alias) {
                $alias = mb_strtolower($alias);
                if (mb_strlen($alias) > $bestLength && str_contains($name, $alias)) {
                    $best = $id;
                    $bestLength = mb_strlen($alias);
                }
            }
        }

        return $best;
    }

    private function unit(?string $unit): ?string
    {
        $unit = mb_strtolower(trim((string) $unit));
        if ($unit === '') {
            return 'kg';
        }
        $units = config('agri.prices.units');
        foreach (array_keys($units) as $known) {
            if ($unit === mb_strtolower($known) || str_contains($unit, mb_strtolower($known))) {
                // Store English unit names only.
                return ['কেজি' => 'kg', 'কুইন্টাল' => 'quintal', 'মণ' => 'maund', 'mon' => 'maund', 'টন' => 'ton'][$known] ?? $known;
            }
        }

        return null;
    }

    public static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $clean = str_replace([',', '৳', 'টাকা', 'Tk', ' '], '', self::latinDigits((string) $value));
        // "45-50" ranges: take the mean.
        if (preg_match('/^(\d+(?:\.\d+)?)-(\d+(?:\.\d+)?)$/', $clean, $m)) {
            return ((float) $m[1] + (float) $m[2]) / 2;
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    public static function latinDigits(string $text): string
    {
        return strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
    }
}
