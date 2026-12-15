<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One grant of consent for one purpose. Withdrawing stamps withdrawn_at; granting again adds a
 * new row, so the log keeps every change (PDPO 2025: specific, informed, withdrawable).
 */
class Consent extends Model
{
    use Audited;

    protected $fillable = ['user_id', 'purpose', 'version', 'granted_at', 'withdrawn_at', 'ip', 'user_agent'];

    protected array $auditHidden = ['user_agent'];

    protected function casts(): array
    {
        return ['granted_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditLabel(): ?string
    {
        return 'consent:'.$this->purpose;
    }

    public function auditDistrict(): ?string
    {
        return $this->auditRelated($this, 'user')?->district;
    }

    /** Whether the user currently allows this purpose. */
    public static function active(int $userId, string $purpose): bool
    {
        return self::query()->where('user_id', $userId)->where('purpose', $purpose)
            ->whereNotNull('granted_at')->whereNull('withdrawn_at')->exists();
    }
}
