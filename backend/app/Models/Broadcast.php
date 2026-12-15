<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Broadcast extends Model
{
    use Audited;

    protected $fillable = ['officer_id', 'district', 'audience', 'body', 'recipients', 'queued', 'status'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'recipients' => 'integer', 'queued' => 'integer'];
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }
}
