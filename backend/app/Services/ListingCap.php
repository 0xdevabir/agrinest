<?php

namespace App\Services;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Listing;
use App\Models\Offer;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * A farmer cannot offer more of a crop than their land can plausibly produce.
 *
 * Per field, the basis is the latest harvest of that crop (or, before harvest, YieldMax's high
 * estimate) plus a tolerance (agri.listing_cap.tolerance). What counts against it, since that
 * season was sown: open listings, plus everything already sold from the field's listings.
 * Selling must not free the cap again.
 *
 * Without a field, the cap is the farmer's total for that crop across all their fields, minus
 * open listings without a field and the farmer's offers to buy posts (pending or accepted).
 *
 * Land that never grew the crop is capped by what its area could yield in one season, so a
 * made-up 100 tonnes cannot be listed.
 */
class ListingCap
{
    private const ACRES_PER_HA = 2.47105;

    public function __construct(private Agronomy $agronomy) {}

    /** The most this field can still list of the crop, in kg; null when it never grew the crop. */
    public function remainingKg(Field $field, string $crop): ?float
    {
        $cycle = $this->basisCycle($field, $crop);
        if (! $cycle) {
            return null;
        }

        $expected = $cycle->status === 'harvested' && $cycle->actual_yield_kg
            ? $cycle->actual_yield_kg
            : $this->agronomy->estimateYield($field, $cycle)['high_kg'];
        $used = $this->listedOnField($field, $crop) + $this->soldFromField($field, $crop, $cycle->sown_on);

        return max(0, round($this->withTolerance($expected) - $used, 2));
    }

    /**
     * Throws a 422 (message in the request locale, plus message_en) if the quantity is over the cap.
     */
    public function assert(?int $fieldId, string $crop, float $quantityKg, ?int $farmerId = null): void
    {
        if (! config('agri.listing_cap.enabled')) {
            return;
        }
        if ($fieldId) {
            $field = Field::find($fieldId);
            $remaining = $field ? ($this->remainingKg($field, $crop) ?? $this->uncycledFieldRemaining($field, $crop)) : null;
        } elseif ($farmerId) {
            $remaining = $this->farmerRemainingKg($farmerId, $crop);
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

    /** What the farmer can still offer of the crop without naming a field (listings or buy posts). */
    public function farmerRemainingKg(int $farmerId, string $crop): float
    {
        $fields = Field::where('farmer_id', $farmerId)->get();
        $remaining = null;
        $since = null;
        foreach ($fields as $field) {
            $r = $this->remainingKg($field, $crop);
            if ($r !== null) {
                $remaining = ($remaining ?? 0) + $r;
                $sown = $this->basisCycle($field, $crop)->sown_on;
                $since = $since && $since->lt($sown) ? $since : $sown;
            }
        }

        if ($remaining === null) {
            // Never grown here: one season of what the farmer's land could yield of it.
            $remaining = $this->withTolerance($this->potentialKg((float) $fields->sum('area_acres'), $crop));
            $since = now()->subYear();
            // Field-linked open listings of the crop count too, since no field has a season basis.
            $linked = Listing::where('farmer_id', $farmerId)->whereNotNull('field_id')->where('crop', $crop);
            $remaining -= (float) (clone $linked)->where('status', 'open')->sum('quantity_kg');
            $remaining -= (float) Offer::where('status', 'accepted')->whereIn('listing_id', (clone $linked)->select('id'))
                ->where('created_at', '>=', $since->copy()->startOfDay())->sum('quantity_kg');
        }

        return max(0, round($remaining - $this->unlinkedUse($farmerId, $crop, $since), 2));
    }

    /** One season's high yield for this area of land, in kg. With no land at all, a small fixed amount. */
    public function potentialKg(float $acres, string $crop): float
    {
        if ($acres <= 0) {
            return (float) config('agri.listing_cap.no_land_kg', 500);
        }
        $tPerHa = (float) config("agri.crops.$crop.t_per_ha", 3);

        return $acres / self::ACRES_PER_HA * $tPerHa * 1000 * 1.25;
    }

    private function uncycledFieldRemaining(Field $field, string $crop): float
    {
        $cap = $this->withTolerance($this->potentialKg((float) $field->area_acres, $crop));
        $used = $this->listedOnField($field, $crop) + $this->soldFromField($field, $crop, now()->subYear());

        return max(0, round($cap - $used, 2));
    }

    private function basisCycle(Field $field, string $crop): ?CropCycle
    {
        return CropCycle::where('field_id', $field->id)->where('crop', $crop)
            ->whereIn('status', ['active', 'harvested'])
            ->orderByRaw("case when status = 'active' then 0 else 1 end")->latest('id')->first();
    }

    private function withTolerance(float $kg): float
    {
        return $kg * (1 + (float) config('agri.listing_cap.tolerance'));
    }

    private function listedOnField(Field $field, string $crop): float
    {
        return (float) Listing::where('field_id', $field->id)->where('crop', $crop)->where('status', 'open')->sum('quantity_kg');
    }

    /** Accepted deals on this field's listings of the crop since the season was sown. */
    private function soldFromField(Field $field, string $crop, Carbon $since): float
    {
        return (float) Offer::where('status', 'accepted')
            ->whereIn('listing_id', Listing::where('field_id', $field->id)->where('crop', $crop)->select('id'))
            ->where('created_at', '>=', $since->copy()->startOfDay())
            ->sum('quantity_kg');
    }

    /** Open listings without a field, deals sold from them, and the farmer's offers to buy posts. */
    private function unlinkedUse(int $farmerId, string $crop, ?Carbon $since): float
    {
        $since = ($since ?? now()->subYear())->copy()->startOfDay();
        $unlinked = Listing::where('farmer_id', $farmerId)->whereNull('field_id')->where('crop', $crop);

        $open = (float) (clone $unlinked)->where('status', 'open')->sum('quantity_kg');
        $sold = (float) Offer::where('status', 'accepted')->whereIn('listing_id', (clone $unlinked)->select('id'))
            ->where('created_at', '>=', $since)->sum('quantity_kg');
        $toPosts = (float) Offer::where('farmer_id', $farmerId)->whereIn('status', ['pending', 'accepted'])
            ->whereNotNull('buy_post_id')
            ->whereHas('buyPost', fn ($q) => $q->where('crop', $crop))
            ->where('created_at', '>=', $since)->sum('quantity_kg');

        return $open + $sold + $toPosts;
    }
}
