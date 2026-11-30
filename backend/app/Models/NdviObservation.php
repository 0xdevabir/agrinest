<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NdviObservation extends Model
{
    protected $fillable = ['field_id', 'date_from', 'date_to', 'mean', 'min', 'max', 'stdev', 'sample_count', 'source', 'fetched_at'];

    protected function casts(): array
    {
        return ['date_from' => 'date', 'date_to' => 'date', 'mean' => 'float', 'min' => 'float', 'max' => 'float', 'stdev' => 'float', 'fetched_at' => 'datetime'];
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }
}
