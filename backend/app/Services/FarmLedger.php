<?php

namespace App\Services;

use App\Models\CropCycle;
use App\Models\LedgerEntry;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Profit and loss per crop cycle: costs and income the farmer wrote down, plus market deals
 * closed in AgriNest for that land and crop (those count as verified income).
 */
class FarmLedger
{
    public const DECIMALS_PER_BIGHA = 33;

    /** @return list<array<string, mixed>> one row per cycle, newest first */
    public function summary(User $farmer): array
    {
        $cycles = CropCycle::query()->whereHas('field', fn ($q) => $q->where('farmer_id', $farmer->id))
            ->with('field:id,name,area_acres')->latest('sown_on')->limit(20)->get();
        $entries = LedgerEntry::where('farmer_id', $farmer->id)->get()->groupBy('crop_cycle_id');
        $deals = $this->deals($farmer);

        return $cycles->map(function (CropCycle $c) use ($entries, $deals) {
            $own = $entries->get($c->id, collect());
            $cost = (float) $own->where('kind', 'cost')->sum('amount_tk');
            $typedIncome = (float) $own->where('kind', 'income')->sum('amount_tk');
            $sold = $deals->filter(fn ($d) => $d->listing?->field_id === $c->field_id && $d->listing?->crop === $c->crop
                && $d->updated_at >= $c->sown_on && (! $c->harvested_on || $d->updated_at <= $c->harvested_on->copy()->addMonths(6)));
            $market = (float) $sold->sum(fn ($d) => $d->quantity_kg * $d->price_per_kg);
            $income = $typedIncome + $market;
            $bigha = $c->field ? $c->field->area_acres * 100 / self::DECIMALS_PER_BIGHA : 0;

            return [
                'cycle_id' => $c->id, 'crop' => $c->crop, 'field' => $c->field?->name, 'status' => $c->status,
                'sown_on' => $c->sown_on?->toDateString(), 'harvested_on' => $c->harvested_on?->toDateString(),
                'cost_tk' => round($cost), 'income_tk' => round($income), 'market_income_tk' => round($market),
                'profit_tk' => round($income - $cost),
                'profit_per_bigha_tk' => $bigha > 0 ? (int) round(($income - $cost) / $bigha) : null,
                'costs_by_category' => $own->where('kind', 'cost')->groupBy('category')->map(fn ($g) => round($g->sum('amount_tk')))->all(),
                'entries' => $own->sortByDesc('spent_on')->values()->map(fn ($e) => [
                    'id' => $e->id, 'kind' => $e->kind, 'category' => $e->category, 'amount_tk' => $e->amount_tk,
                    'note' => $e->note, 'spent_on' => $e->spent_on->toDateString(),
                ])->all(),
            ];
        })->values()->all();
    }

    /** Totals for the Krishi Passport: what the farmer recorded, and how much of the income is verified. */
    public function passportFacts(User $farmer): ?array
    {
        $rows = collect($this->summary($farmer))->filter(fn ($r) => $r['cost_tk'] > 0);
        if ($rows->isEmpty()) {
            return null;
        }

        return [
            'cycles_recorded' => $rows->count(),
            'cost_tk' => (int) $rows->sum('cost_tk'),
            'income_tk' => (int) $rows->sum('income_tk'),
            'verified_income_tk' => (int) $rows->sum('market_income_tk'),
            'profit_tk' => (int) $rows->sum('profit_tk'),
            'note' => 'Costs are recorded by the farmer; verified income comes from deals closed in AgriNest.',
        ];
    }

    private function deals(User $farmer): Collection
    {
        return Offer::query()->where('farmer_id', $farmer->id)->where('status', 'accepted')->whereNotNull('listing_id')
            ->with('listing:id,field_id,crop')->get(['id', 'listing_id', 'quantity_kg', 'price_per_kg', 'updated_at']);
    }
}
