<?php

namespace App\Services;

use App\Models\Field;
use App\Models\IncentiveBeneficiary;
use App\Models\IncentiveProgram;

/**
 * Lists the farmers a program is meant for, from the land record: land in the program's area
 * growing the program's crop, with the farmer's total such land inside the size limits.
 * Land added in the two weeks before the program is flagged for a closer look.
 */
class IncentiveEligibility
{
    public const NEW_LAND_DAYS = 14;

    /** Adds missing eligible farmers; never touches anyone already listed. Returns how many were added. */
    public function refresh(IncentiveProgram $program): int
    {
        $fields = Field::query()
            ->whereHas('farmer', fn ($q) => $q->where('role', 'farmer'))
            ->whereHas('activeCycle', fn ($q) => $q->where('crop', $program->crop))
            ->when($program->district, fn ($q, $d) => $q->where('district', $d))
            ->when($program->upazila, fn ($q, $u) => $q->where('upazila', $u))
            ->get(['id', 'farmer_id', 'area_acres', 'created_at']);

        $listed = IncentiveBeneficiary::where('program_id', $program->id)->pluck('farmer_id')->flip();
        $added = 0;
        foreach ($fields->groupBy('farmer_id') as $farmerId => $own) {
            $acres = (float) $own->sum('area_acres');
            if ($listed->has($farmerId) || $acres < $program->min_acres || ($program->max_acres !== null && $acres > $program->max_acres)) {
                continue;
            }
            $cutoff = ($program->created_at ?? now())->copy()->subDays(self::NEW_LAND_DAYS);
            $flags = $own->every(fn ($f) => $f->created_at >= $cutoff) ? ['new_land'] : [];
            IncentiveBeneficiary::create([
                'program_id' => $program->id, 'farmer_id' => $farmerId,
                'field_id' => $own->sortByDesc('area_acres')->first()->id,
                'acres' => round($acres, 3), 'flags' => $flags,
            ]);
            $added++;
        }

        return $added;
    }
}
