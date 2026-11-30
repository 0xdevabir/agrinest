<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One opening of a shared passport: when, how, and a keyed hash of the viewer's IP. */
class PassportView extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['passport_share_id', 'ip_hash', 'via', 'agent', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(PassportShare::class, 'passport_share_id');
    }
}
