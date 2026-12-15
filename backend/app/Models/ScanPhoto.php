<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScanPhoto extends Model
{
    protected $fillable = ['scan_id', 'path'];

    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class);
    }
}
