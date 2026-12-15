<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Questions in an officer's area. District officers see their district. Upazila and union
     * officers see questions about land in their area, or, with no land named, from farmers
     * whose profile lies in their area.
     */
    public function scopeForOfficer(Builder $query, User $user): Builder
    {
        $query->where('district', $user->district ?? '');
        if ($user->officerLevel() === 'district') {
            return $query;
        }

        return $query->where(fn ($q) => $q
            ->whereIn('field_id', Field::query()->visibleTo($user)->select('id'))
            ->orWhere(fn ($w) => $w->whereNull('field_id')
                ->whereIn('farmer_id', $user->applyOfficerArea(User::query()->where('role', 'farmer'))->select('id'))));
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'assistant_message_id');
    }
}
