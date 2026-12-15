<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One consented Krishi Passport share link. Not using the generic Audited trait on purpose:
 * it would copy the snapshot and encrypted token into the trail. App\Services\Passport writes
 * explicit audit entries for create and revoke instead.
 */
class PassportShare extends Model
{
    protected $fillable = ['user_id', 'consent_id', 'token_hash', 'token_encrypted', 'purpose', 'scope', 'snapshot', 'snapshot_hash', 'signature', 'score', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash', 'token_encrypted', 'snapshot'];

    protected function casts(): array
    {
        return [
            'token_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'view_count' => 'integer',
            'score' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function consent(): BelongsTo
    {
        return $this->belongsTo(Consent::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(PassportView::class);
    }

    /** active | expired | revoked. Withdrawing the consent elsewhere also ends the share. */
    public function state(): string
    {
        if ($this->revoked_at || ($this->consent && $this->consent->withdrawn_at)) {
            return 'revoked';
        }

        return $this->expires_at->isPast() ? 'expired' : 'active';
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function auditLabel(): string
    {
        return 'passport:'.$this->purpose;
    }

    public function auditDistrict(): ?string
    {
        return $this->relationLoaded('user') ? $this->user?->district : $this->user()->value('district');
    }
}
