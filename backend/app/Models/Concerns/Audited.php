<?php

namespace App\Models\Concerns;

use App\Services\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Writes every create, change and delete of the model to the audit trail. */
trait Audited
{
    protected static function bootAudited(): void
    {
        static::created(fn ($m) => $m->audit('created', [], $m->auditable($m->getAttributes())));
        static::deleted(fn ($m) => $m->audit('deleted', $m->auditable($m->getAttributes()), []));
        static::updated(function ($m) {
            $after = $m->auditable($m->getChanges());
            if ($after) {
                $event = $after['status'] ?? (isset($after['done_at']) ? 'done' : 'updated');
                $m->audit($event, Arr::only($m->auditable($m->getRawOriginal()), array_keys($after)), $after);
            }
        });
    }

    /** Columns that are noise or secrets; the model adds its own with $auditHidden. */
    private function auditable(array $values): array
    {
        return Arr::except($values, ['password', 'remember_token', 'created_at', 'updated_at', ...($this->auditHidden ?? [])]);
    }

    private function audit(string $event, array $before, array $after): void
    {
        app(Audit::class)->record(
            Str::snake(class_basename($this)).'.'.$event,
            $this,
            array_filter(['before' => $before, 'after' => $after]),
        );
    }

    public function auditLabel(): ?string
    {
        return $this->name ?? $this->title ?? $this->auditRelated($this, 'field')?->name ?? $this->crop ?? null;
    }

    public function auditDistrict(): ?string
    {
        return $this->district
            ?? $this->auditRelated($this, 'field')?->district
            ?? $this->auditRelated($this, 'farmer')?->district
            ?? $this->auditRelated($this->auditRelated($this, 'offer'), 'farmer')?->district
            ?? null;
    }

    /**
     * A related model for the audit row. Uses the loaded relation when there is one, otherwise
     * one explicit query that is not attached to the model: audits run inside loops (closing a
     * listing rejects every offer), where a lazy load would be an N+1, and attaching the
     * relation would change what the API returns.
     */
    protected function auditRelated(?Model $model, string $relation): ?Model
    {
        if (! $model || ! method_exists($model, $relation)) {
            return null;
        }

        return $model->relationLoaded($relation) ? $model->getRelation($relation) : $model->{$relation}()->first();
    }
}
