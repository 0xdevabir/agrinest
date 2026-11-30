<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One detected disease cluster. Rows are rewritten by OutbreakDetector on every run, so the model is
 * not Audited row-by-row (that would log every 30-minute refresh); the detector audits each real
 * change instead: detected, grew, shrank, resolved, farmers alerted.
 */
class Outbreak extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'center_lat' => 'float',
            'center_lng' => 'float',
            'radius_km' => 'float',
            'weighted_cases' => 'float',
            'favourability' => 'float',
            'risk_score' => 'float',
            'case_count' => 'integer',
            'verified_count' => 'integer',
            'scan_ids' => 'array',
            'weather_cached' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(OutbreakAlert::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'active');
    }

    public function auditLabel(): ?string
    {
        return 'outbreak:'.$this->disease;
    }

    public function auditDistrict(): ?string
    {
        return $this->district;
    }
}
