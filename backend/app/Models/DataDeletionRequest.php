<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;

/** A user's request to erase their data. Identity is anonymised at once; the rest waits for admin review. */
class DataDeletionRequest extends Model
{
    use Audited;

    protected $fillable = ['user_id', 'status', 'reason', 'ip', 'anonymised_at', 'completed_at'];

    protected function casts(): array
    {
        return ['anonymised_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function auditLabel(): ?string
    {
        return 'deletion-request:'.$this->user_id;
    }

    public function auditDistrict(): ?string
    {
        return null;
    }
}
