<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IncentiveProgram extends Model
{
    use Audited;

    protected $fillable = ['name_bn', 'name_en', 'district', 'upazila', 'crop', 'min_acres', 'max_acres', 'items', 'status', 'created_by', 'ends_on'];

    protected function casts(): array
    {
        return ['items' => 'array', 'min_acres' => 'float', 'max_acres' => 'float', 'ends_on' => 'date'];
    }

    public function beneficiaries(): HasMany
    {
        return $this->hasMany(IncentiveBeneficiary::class, 'program_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Officers of the program's district (any level) and admins work on it. */
    public function isManagedBy(User $user): bool
    {
        return $user->isRole('admin') || ($user->isRole('officer') && ($this->district === null || $user->district === $this->district));
    }

    public function auditLabel(): ?string
    {
        return $this->name_bn;
    }
}
