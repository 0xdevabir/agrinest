<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A farmer's question the assistant could not settle, waiting for (or answered by) a district officer. */
class OfficerQuestion extends Model
{
    protected $fillable = ['farmer_id', 'asked_by', 'field_id', 'assistant_message_id', 'district', 'question', 'ai_answer', 'status', 'answer', 'answered_by', 'answered_at'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime'];
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'assistant_message_id');
    }
}
