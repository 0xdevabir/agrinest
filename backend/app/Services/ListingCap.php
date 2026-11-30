<?php

namespace App\Services;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Listing;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * A farmer cannot list more of a crop than their field can plausibly produce: the latest
 * harvest of that crop on the field (or, before harvest, YieldMax's high estimate), plus a
 * tolerance (agri.listing_cap.tolerance), minus what is already listed and open.
 * Listings without a field are checked against the farmer's total for that crop.
 */
class ListingCap
{
    public function __construct(private Agronomy $agronomy) {}

    /** The most this field can still list of the crop, in kg; null when there is no basis for a cap. */
    public function remainingKg(Field $field, string $crop): ?float
    {
        $cycle = CropCycle::where('field_id', $field->id)->where('crop', $crop)
            ->whereIn('status', ['active', 'harvested'])
            ->orderByRaw("case when status = 'active' then 0 else 1 end")->latest('id')->first();
        if (! $cycle) {
            return null;
        }

        $expected = $cycle->status === 'harvested' && $cycle->actual_yield_kg
            ? $cycle->actual_yield_kg
            : $this->agronomy->estimateYield($field, $cycle)['high_kg'];
        $cap = $expected * (1 + (float) config('agri.listing_cap.tolerance'));
        $listed = (float) Listing::where('field_id', $field->id)->where('crop', $crop)->where('status', 'open')->sum('quantity_kg');

        return max(0, round($cap - $listed, 2));
    }

    /**
     * Throws a 422 (message in the request locale, plus message_en) if the quantity is over the cap.
     * Without a field, the cap is the farmer's total for that crop across all their fields, so leaving
     * field_id out cannot skip the check. A crop the farmer has never grown here stays uncapped (stored produce).
     */
    public function assert(?int $fieldId, string $crop, float $quantityKg, ?int $farmerId = null): void
    {
        if (! config('agri.listing_cap.enabled')) {
            return;
        }
        if ($fieldId) {
            $field = Field::find($fieldId);
            $remaining = $field ? $this->remainingKg($field, $crop) : null;
        } elseif ($farmerId) {
            $remaining = null;
            foreach (Field::where('farmer_id', $farmerId)->get() as $field) {
                $r = $this->remainingKg($field, $crop);
                if ($r !== null) {
                    $remaining = ($remaining ?? 0) + $r;
                }
            }
            // Listings of this crop with no field also use up the farmer's total.
            if ($remaining !== null) {
                $unlinked = (float) Listing::where('farmer_id', $farmerId)->whereNull('field_id')
                    ->where('crop', $crop)->where('status', 'open')->sum('quantity_kg');
                $remaining = max(0, round($remaining - $unlinked, 2));
            }
        } else {
            return;
        }
        if ($remaining !== null && $quantityKg > $remaining) {
            $max = number_format($remaining, 0, '.', '');
            $msg = __('reach.listing_cap', ['max' => $max]);
            // Same shape as a validation error, plus the English text and the number for the UI.
            throw new HttpResponseException(response()->json([
                'message' => $msg,
                'message_en' => __('reach.listing_cap', ['max' => $max], 'en'),
                'errors' => ['quantity_kg' => [$msg]],
                'max_quantity_kg' => (float) $max,
            ], 422));
        }
    }
}
