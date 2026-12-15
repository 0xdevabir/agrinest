<?php

namespace App\Services;

/**
 * Turns a cited nutrient recommendation (kg/ha) into kilograms and bags of each product for one
 * piece of land, with the urea split schedule and an estimate at government prices.
 */
class Fertilizer
{
    public const ACRES_PER_HECTARE = 2.47105;

    /** @return list<array{crop: string, season: string, bn: string, en: string}> */
    public function supported(): array
    {
        $out = [];
        foreach (config('fertilizer.recommendations') as $crop => $seasons) {
            foreach ($seasons as $season => $r) {
                $out[] = ['crop' => $crop, 'season' => $season, 'bn' => config("agri.crops.$crop.bn").' — '.$r['bn'], 'en' => config("agri.crops.$crop.en").' — '.$r['en']];
            }
        }

        return $out;
    }

    /** Null when there is no cited recommendation for this crop and season. */
    public function plan(string $crop, ?string $season, float $acres): ?array
    {
        $seasons = config("fertilizer.recommendations.$crop") ?? [];
        $season ??= array_key_first($seasons);
        $rec = $season ? ($seasons[$season] ?? null) : null;
        if (! $rec) {
            return null;
        }

        $hectares = $acres / self::ACRES_PER_HECTARE;
        $prices = config('fertilizer.prices.tk_per_kg');
        $items = [];
        $total = 0;
        foreach (config('fertilizer.products') as $id => $p) {
            $perHa = ($rec['nutrients'][$p['nutrient']] ?? 0) / $p['share'];
            if ($perHa <= 0) {
                continue;
            }
            $kg = round($perHa * $hectares, 1);
            $cost = isset($prices[$id]) ? (int) round($kg * $prices[$id]) : null;
            $total += $cost ?? 0;
            $items[] = [
                'id' => $id, 'bn' => $p['bn'], 'en' => $p['en'],
                'kg' => $kg,
                'kg_per_acre' => round($perHa / self::ACRES_PER_HECTARE, 1),
                'bags' => $p['bag_kg'] ? round($kg / $p['bag_kg'], 2) : null,
                'when' => $id === 'urea' ? 'split' : 'basal', // everything else goes in at final land preparation
                'tk' => $cost,
            ];
        }

        $urea = collect($items)->firstWhere('id', 'urea');
        $splits = $urea ? array_map(fn ($day) => ['days_after_transplanting' => $day, 'kg' => round($urea['kg'] / count($rec['urea_splits']), 1)], $rec['urea_splits']) : [];

        return [
            'crop' => $crop, 'season' => $season, 'acres' => round($acres, 3),
            'items' => $items,
            'urea_splits' => $splits,
            'estimated_tk' => $total,
            'prices' => ['as_of' => config('fertilizer.prices.as_of'), 'source' => config('fertilizer.prices.source')],
            'source' => $rec['source'],
        ];
    }
}
