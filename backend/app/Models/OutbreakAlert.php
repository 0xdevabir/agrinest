<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A farmer warned about one outbreak. Unique per (outbreak, farmer): nobody is warned twice. */
class OutbreakAlert extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['distance_km' => 'float', 'case_count' => 'integer'];
    }

    public function outbreak(): BelongsTo
    {
        return $this->belongsTo(Outbreak::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }
}
