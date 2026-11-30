<?php

namespace App\Services\Disaster;

use App\Models\CropCycle;
use App\Models\Field;
use App\Services\Agronomy;
use App\Services\Prices\PriceInsights;

/**
 * Expected loss = the field's YieldMax estimate (area × crop yield × health × weather × history)
 * × the share lost, priced at the latest DAM wholesale price, else the crop's reference price,
 * else the configured fallback. Every number is kept on the report so it can be explained later.
 */
class LossEstimator
{
    public function __construct(private Agronomy $agronomy, private PriceInsights $prices) {}

    /**
     * @return array{crop: string, area_acres: float, expected_kg: int, price_per_kg: float, price_source: string, loss_kg: int, loss_bdt: float}
     */
    public function estimate(Field $field, ?CropCycle $cycle, string $crop, int $lossPct): array
    {
        // A field with nothing planted on record still has the crop the farmer says was lost.
        $cycle ??= new CropCycle(['crop' => $crop, 'status' => 'active']);
        $expected = (int) $this->agronomy->estimateYield($field, $cycle)['mid_kg'];
        [$price, $source] = $this->price($crop);

        return [
            'crop' => $crop,
            'area_acres' => round((float) $field->area_acres, 3),
            'expected_kg' => $expected,
            'price_per_kg' => $price,
            'price_source' => $source,
        ] + $this->loss($expected, $price, $lossPct);
    }

    /** @return array{loss_kg: int, loss_bdt: float} */
    public function loss(int $expectedKg, float $pricePerKg, int $lossPct): array
    {
        $pct = max(0, min(100, $lossPct));
        $kg = (int) round($expectedKg * $pct / 100);

        return ['loss_kg' => $kg, 'loss_bdt' => round($kg * $pricePerKg, 2)];
    }

    /** @return array{0: float, 1: string} Tk/kg and where it came from */
    public function price(string $crop): array
    {
        $dam = $this->prices->referencePrices()[$crop] ?? null;
        if ($dam) {
            return [(float) $dam, 'dam'];
        }
        $reference = config("agri.crops.$crop.price");
        if ($reference) {
            return [(float) $reference, 'reference'];
        }

        return [(float) config('disaster.fallback_price_per_kg'), 'fallback'];
    }
}
