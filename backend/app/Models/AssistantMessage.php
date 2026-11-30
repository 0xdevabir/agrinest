<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One Krishi Bondhu question and its answer. Text only: no audio is ever stored. */
class AssistantMessage extends Model
{
    protected $fillable = ['user_id', 'field_id', 'question', 'answer_bn', 'answer_en', 'citations', 'confidence', 'needs_officer', 'safety_flags', 'mode', 'lang', 'context'];

    protected function casts(): array
    {
        return ['citations' => 'array', 'safety_flags' => 'array', 'context' => 'array', 'needs_officer' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }

    public function officerQuestion(): HasOne
    {
        return $this->hasOne(OfficerQuestion::class);
    }
}
