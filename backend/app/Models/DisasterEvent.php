<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A declared (or weather-suggested) disaster over districts/upazilas and a date range. */
class DisasterEvent extends Model
{
    use Audited;

    public const TYPES = ['flood', 'flash_flood', 'cyclone', 'hailstorm', 'drought', 'cold_wave'];

    protected $fillable = ['type', 'name', 'districts', 'upazilas', 'starts_on', 'ends_on', 'status', 'source', 'declared_by', 'note', 'signal', 'notified_at', 'is_demo'];

    protected function casts(): array
    {
        return [
            'districts' => 'array',
            'upazilas' => 'array',
            'signal' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'notified_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function reports(): HasMany
    {
        return $this->hasMany(DamageReport::class);
    }

    public function declarer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    /** Fields inside the event's area. A field with no upazila on record is counted in its district. */
    public function affectedFields(): Builder
    {
        $upazilas = array_values(array_filter($this->upazilas ?? []));

        return Field::query()
            ->whereIn('district', $this->districts ?? [])
            ->when($upazilas, fn ($q) => $q->where(fn ($w) => $w->whereIn('upazila', $upazilas)->orWhereNull('upazila')));
    }

    public function covers(Field $field): bool
    {
        if (! in_array($field->district, $this->districts ?? [], true)) {
            return false;
        }
        $upazilas = array_values(array_filter($this->upazilas ?? []));

        return ! $upazilas || $field->upazila === null || in_array($field->upazila, $upazilas, true);
    }

    /** Officers act on events that touch their district; admins on all. */
    public function isManagedBy(User $user): bool
    {
        return $user->isRole('admin') || ($user->isRole('officer') && in_array($user->district, $this->districts ?? [], true));
    }

    /** Reports are accepted while active, until the grace period after the end date. */
    public function acceptsReports(): bool
    {
        return $this->status === 'active'
            && (! $this->ends_on || today()->lte($this->ends_on->copy()->addDays((int) config('disaster.report_grace_days'))));
    }

    public function auditLabel(): ?string
    {
        return $this->name;
    }

    public function auditDistrict(): ?string
    {
        return implode(', ', $this->districts ?? []) ?: null;
    }
}
