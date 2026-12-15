<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncentiveBeneficiary extends Model
{
    use Audited;

    protected $fillable = ['program_id', 'farmer_id', 'field_id', 'acres', 'status', 'flags', 'reason', 'approved_by', 'approved_at', 'distributed_by', 'distributed_at'];

    protected function casts(): array
    {
        return ['flags' => 'array', 'acres' => 'float', 'approved_at' => 'datetime', 'distributed_at' => 'datetime'];
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(IncentiveProgram::class, 'program_id');
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }

    /** Officers act only on farmers whose land is in their own area (union, upazila or district). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isRole('admin') ? $query : $query->whereHas('field', fn ($q) => $q->visibleTo($user));
    }

    public function auditDistrict(): ?string
    {
        return $this->auditRelated($this, 'program')?->district;
    }
}
