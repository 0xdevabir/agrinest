<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One commodity's price at one market on one day, from one source. Ingested in bulk; each run is audited. */
class MarketPrice extends Model
{
    protected $fillable = ['commodity', 'variety', 'district', 'market', 'wholesale_min', 'wholesale_max', 'retail_min', 'retail_max', 'unit', 'price_date', 'source', 'fetched_at'];

    protected function casts(): array
    {
        return [
            'wholesale_min' => 'float',
            'wholesale_max' => 'float',
            'retail_min' => 'float',
            'retail_max' => 'float',
            'price_date' => 'date',
            'fetched_at' => 'datetime',
        ];
    }
}
