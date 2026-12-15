<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One farmer's crop-damage report for one field in one disaster event. */
class DamageReport extends Model
{
    use Audited;

    public const VERIFIED = ['approved', 'adjusted'];

    protected $fillable = [
        'disaster_event_id', 'field_id', 'crop_cycle_id', 'farmer_id', 'submitted_by', 'crop', 'damage_type', 'loss_pct',
        'area_acres', 'expected_kg', 'price_per_kg', 'price_source', 'loss_kg', 'loss_bdt', 'note', 'photos', 'voice_path',
        'district', 'upazila', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'photos' => 'array',
            'loss_pct' => 'integer',
            'verified_loss_pct' => 'integer',
            'area_acres' => 'float',
            'expected_kg' => 'integer',
            'price_per_kg' => 'float',
            'loss_kg' => 'integer',
            'loss_bdt' => 'float',
            'verified_loss_kg' => 'integer',
            'verified_loss_bdt' => 'float',
            'reviewed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(DisasterEvent::class, 'disaster_event_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Farmers see their own, agents their farmers', officers their district's. Admins read only aggregates. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            'farmer' => $query->where('farmer_id', $user->id),
            'agent' => $query->where(fn ($q) => $q->where('submitted_by', $user->id)->orWhereIn('farmer_id', User::where('agent_id', $user->id)->select('id'))),
            'officer' => $query->whereIn('field_id', Field::query()->visibleTo($user)->select('id')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function isVisibleTo(User $user): bool
    {
        return self::query()->visibleTo($user)->whereKey($this->id)->exists();
    }

    /** Only an officer whose area (district, upazila or union) holds the land verifies it. */
    public function isVerifiableBy(User $user): bool
    {
        return $user->isRole('officer') && $this->field !== null && $this->field->isVisibleTo($user);
    }

    public function isVerified(): bool
    {
        return in_array($this->status, self::VERIFIED, true);
    }

    public function auditLabel(): ?string
    {
        return $this->field?->name ? "{$this->field->name} ({$this->crop})" : $this->crop;
    }

    public function auditDistrict(): ?string
    {
        return $this->district;
    }
}
