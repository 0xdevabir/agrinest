<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An agent asks to manage an existing farmer; nothing changes until the farmer approves. */
class FarmerClaim extends Model
{
    use Audited;

    protected $fillable = ['agent_id', 'farmer_id', 'status', 'decided_at'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function auditLabel(): ?string
    {
        return $this->agent?->name.' → '.$this->farmer?->name;
    }
}
