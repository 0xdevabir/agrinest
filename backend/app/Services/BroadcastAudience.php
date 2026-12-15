<?php

namespace App\Services;

use App\Models\User;
use App\Support\Area;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which farmers an officer's advisory reaches: owners of land the officer can see, optionally
 * narrowed by the crop growing now, a union inside the officer's area, or land at risk.
 */
class BroadcastAudience
{
    /** @param array{crop?: ?string, union?: ?string, risk?: ?string} $filters */
    public function farmers(User $officer, array $filters): Builder
    {
        return User::query()->where('role', 'farmer')->whereHas('fields', function ($q) use ($officer, $filters) {
            $q->visibleTo($officer)
                ->when($filters['union'] ?? null, fn ($q, $union) => $q->where('union_name', Area::union($union)))
                ->when($filters['crop'] ?? null, fn ($q, $crop) => $q->whereHas('activeCycle', fn ($c) => $c->where('crop', $crop)))
                ->when(($filters['risk'] ?? null) === 'health', fn ($q) => $q->whereIn('health_status', ['urgent', 'treat']))
                ->when(($filters['risk'] ?? null) === 'weather', fn ($q) => $q->where('weather_risk', 'high'));
        });
    }
}
