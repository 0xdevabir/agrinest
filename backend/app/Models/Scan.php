<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Scan extends Model
{
    use Audited;

    /** Derived or technical columns: not decisions anyone made. */
    protected array $auditHidden = ['severity', 'idempotency_key'];

    protected $fillable = ['field_id', 'crop_cycle_id', 'submitted_by', 'note', 'ai', 'status', 'reviewed_by', 'reviewed_at', 'verdict', 'idempotency_key', 'severity', 'officer_label'];

    /**
     * Writing `ai` also writes `severity` (its severity, as a column the officer queue sorts on
     * in SQL). A mutator rather than a model event, so it holds even with events turned off.
     */
    protected function ai(): Attribute
    {
        return Attribute::set(function ($value) {
            $ai = is_string($value) ? json_decode($value, true) : $value;
            $severity = is_array($ai) ? ($ai['severity'] ?? null) : null;

            return [
                'ai' => $value === null ? null : (is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE)),
                'severity' => in_array($severity, ['none', 'low', 'medium', 'high'], true) ? $severity : null,
            ];
        });
    }

    protected function casts(): array
    {
        return ['ai' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(CropCycle::class, 'crop_cycle_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ScanPhoto::class);
    }

    public function guidance(): HasOne
    {
        return $this->hasOne(Guidance::class);
    }

    /** The verdict the AI's severity suggests; the same mapping pre-fills the officer's review form. */
    public function aiVerdict(): string
    {
        return ['none' => 'healthy', 'low' => 'watch', 'medium' => 'treat', 'high' => 'urgent'][$this->ai['severity'] ?? ''] ?? 'watch';
    }
}
