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
 * Listings without a field are not capped: there is nothing to check them against.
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

    /** Throws a 422 with a Bangla message (and message_en) if the quantity is over the cap. */
    public function assert(?int $fieldId, string $crop, float $quantityKg): void
    {
        if (! config('agri.listing_cap.enabled') || ! $fieldId || ! ($field = Field::find($fieldId))) {
            return;
        }
        $remaining = $this->remainingKg($field, $crop);
        if ($remaining !== null && $quantityKg > $remaining) {
            $max = number_format($remaining, 0, '.', '');
            $bn = __('reach.listing_cap', ['max' => $max], 'bn');
            // Same shape as a validation error, plus the English text and the number for the UI.
            throw new HttpResponseException(response()->json([
                'message' => $bn,
                'message_en' => __('reach.listing_cap', ['max' => $max], 'en'),
                'errors' => ['quantity_kg' => [$bn]],
                'max_quantity_kg' => (float) $max,
            ], 422));
        }
    }
}
