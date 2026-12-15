<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Area;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use Audited, HasApiTokens;

    /** DAE hierarchy: Deputy Director (district), UAO (upazila), SAAO (union). */
    public const OFFICER_LEVELS = ['district', 'upazila', 'union'];

    protected array $auditHidden = ['xp'];

    protected $fillable = ['name', 'phone', 'password', 'role', 'buyer_type', 'organization', 'district', 'upazila', 'union_name', 'village', 'agent_id', 'officer_level'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'xp' => 'integer'];
    }

    protected function upazila(): Attribute
    {
        return Attribute::set(fn ($v) => Area::upazila($v));
    }

    protected function unionName(): Attribute
    {
        return Attribute::set(fn ($v) => Area::union($v));
    }

    public function smsLogs(): HasMany
    {
        return $this->hasMany(SmsLog::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(Field::class, 'farmer_id');
    }

    public function isRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    /** An officer's level; officers created before levels existed work at district level. */
    public function officerLevel(): ?string
    {
        if (! $this->isRole('officer')) {
            return null;
        }

        return in_array($this->officer_level, self::OFFICER_LEVELS, true) ? $this->officer_level : 'district';
    }

    /**
     * The area an officer is responsible for: district always, plus upazila for UAOs and
     * upazila and union for SAAOs. Null for other roles, or an officer with no district.
     *
     * @return array{district: string, upazila: ?string, union_name: ?string, level: string}|null
     */
    public function officerArea(): ?array
    {
        $level = $this->officerLevel();
        if (! $level || ! $this->district) {
            return null;
        }

        return [
            'level' => $level,
            'district' => $this->district,
            'upazila' => in_array($level, ['upazila', 'union'], true) ? $this->upazila : null,
            'union_name' => $level === 'union' ? $this->union_name : null,
        ];
    }

    /**
     * Narrows a query on a table with district / upazila / union_name columns (fields by default)
     * to this officer's area. Matches nothing for a non-officer.
     */
    public function applyOfficerArea(Builder|\Illuminate\Database\Query\Builder $query, string $prefix = ''): Builder|\Illuminate\Database\Query\Builder
    {
        $area = $this->officerArea();
        if (! $area) {
            return $query->whereRaw('1 = 0');
        }
        // A UAO or SAAO with no upazila/union on record sees nothing rather than the whole district.
        if (($area['level'] !== 'district' && ! $area['upazila']) || ($area['level'] === 'union' && ! $area['union_name'])) {
            return $query->whereRaw('1 = 0');
        }
        $query->where($prefix.'district', $area['district']);
        if ($area['level'] !== 'district') {
            $query->where($prefix.'upazila', $area['upazila']);
        }
        if ($area['level'] === 'union') {
            $query->where($prefix.'union_name', $area['union_name']);
        }

        return $query;
    }

    /** Whether a place (district, upazila, union) lies in this officer's area. */
    public function coversArea(?string $district, ?string $upazila = null, ?string $union = null): bool
    {
        $area = $this->officerArea();
        if (! $area || $district !== $area['district']) {
            return false;
        }
        if ($area['level'] !== 'district' && ($area['upazila'] === null || Area::upazila($upazila) !== $area['upazila'])) {
            return false;
        }
        if ($area['level'] === 'union' && ($area['union_name'] === null || Area::union($union) !== $area['union_name'])) {
            return false;
        }

        return true;
    }

    /** A short label of the officer's area, Bangla and English, for headers. */
    public function officerAreaLabel(): ?array
    {
        $area = $this->officerArea();
        if (! $area) {
            return null;
        }

        return match ($area['level']) {
            'union' => ['level' => 'union', 'en' => "{$area['union_name']} union, {$area['upazila']}, {$area['district']}", 'bn' => "{$area['union_name']} ইউনিয়ন, {$area['upazila']}, {$area['district']}"],
            'upazila' => ['level' => 'upazila', 'en' => "{$area['upazila']} upazila, {$area['district']}", 'bn' => "{$area['upazila']} উপজেলা, {$area['district']}"],
            default => ['level' => 'district', 'en' => "{$area['district']} district", 'bn' => "{$area['district']} জেলা"],
        };
    }
}
