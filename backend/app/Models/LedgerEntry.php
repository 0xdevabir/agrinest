<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerEntry extends Model
{
    use Audited;

    public const COSTS = ['seed', 'fertilizer', 'pesticide', 'irrigation', 'labour', 'machinery', 'land_rent', 'transport', 'other'];

    public const INCOMES = ['sale', 'by_product', 'other'];

    protected $fillable = ['farmer_id', 'crop_cycle_id', 'created_by', 'kind', 'category', 'amount_tk', 'note', 'spent_on'];

    protected function casts(): array
    {
        return ['amount_tk' => 'float', 'spent_on' => 'date'];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(CropCycle::class, 'crop_cycle_id');
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }
}
