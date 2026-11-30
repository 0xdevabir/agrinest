<?php

namespace App\Services\Disaster;

use App\Models\DamageReport;
use App\Models\DisasterEvent;
use App\Models\User;

/** JSON shapes for Disaster Shield. Farmer phone numbers are included only for officers. */
class DisasterPresenter
{
    public function event(DisasterEvent $e, User $viewer): array
    {
        $type = config("disaster.types.{$e->type}") ?? ['en' => $e->type, 'bn' => $e->type];
        $manages = $e->isManagedBy($viewer);

        return [
            'id' => $e->id,
            'type' => $e->type,
            'type_label' => $type,
            'name' => $e->name,
            'districts' => $e->districts ?? [],
            'upazilas' => $e->upazilas ?? [],
            'starts_on' => $e->starts_on?->toDateString(),
            'ends_on' => $e->ends_on?->toDateString(),
            'status' => $e->status,
            'source' => $e->source,
            'note' => $e->note,
            'declared_by' => $e->relationLoaded('declarer') ? $e->declarer?->name : null,
            'notified_at' => $e->notified_at?->toIso8601String(),
            'accepts_reports' => $e->acceptsReports(),
            'can_manage' => $manages,
            'signal' => $manages ? $e->signal : null,
            'is_demo' => $e->is_demo,
            'stats' => [
                'reports' => (int) ($e->reports_count ?? 0),
                'pending' => (int) ($e->pending_count ?? 0),
                'verified' => (int) ($e->verified_count ?? 0),
                'verified_loss_kg' => (int) ($e->verified_kg ?? 0),
                'verified_loss_bdt' => round((float) ($e->verified_bdt ?? 0), 2),
            ],
        ];
    }

    public function report(DamageReport $r, User $viewer): array
    {
        $crop = config("agri.crops.{$r->crop}") ?? [];
        $damage = config("disaster.damage_types.{$r->damage_type}") ?? [];
        $farmer = $r->relationLoaded('farmer') ? $r->farmer : null;

        return [
            'id' => $r->id,
            'event_id' => $r->disaster_event_id,
            'event' => $r->relationLoaded('event') && $r->event ? ['id' => $r->event->id, 'name' => $r->event->name, 'type' => $r->event->type] : null,
            'field' => $r->relationLoaded('field') && $r->field ? ['id' => $r->field->id, 'name' => $r->field->name, 'village' => $r->field->village, 'lat' => $r->field->lat, 'lng' => $r->field->lng] : null,
            'farmer' => $farmer ? array_filter([
                'id' => $farmer->id,
                'name' => $farmer->name,
                // Phone numbers only for the officers who must call the farmer to verify.
                'phone' => $viewer->isRole('officer') ? $farmer->phone : null,
            ], fn ($v) => $v !== null) : null,
            'submitted_by' => $r->relationLoaded('submitter') ? $r->submitter?->name : null,
            'on_behalf' => $r->submitted_by !== $r->farmer_id,
            'crop' => $r->crop,
            'crop_label' => ['en' => $crop['en'] ?? $r->crop, 'bn' => $crop['bn'] ?? $r->crop],
            'damage_type' => $r->damage_type,
            'damage_label' => ['en' => $damage['en'] ?? $r->damage_type, 'bn' => $damage['bn'] ?? $r->damage_type],
            'loss_pct' => $r->loss_pct,
            'area_acres' => round($r->area_acres, 2),
            'expected_kg' => $r->expected_kg,
            'price_per_kg' => $r->price_per_kg,
            'price_source' => $r->price_source,
            'loss_kg' => $r->loss_kg,
            'loss_bdt' => $r->loss_bdt,
            'status' => $r->status,
            'verified_loss_pct' => $r->verified_loss_pct,
            'verified_loss_kg' => $r->verified_loss_kg,
            'verified_loss_bdt' => $r->verified_loss_bdt,
            'reviewer' => $r->relationLoaded('reviewer') ? $r->reviewer?->name : null,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'review_note' => $r->review_note,
            'note' => $r->note,
            // Paths stay server-side; the client fetches each through the authenticated route.
            'photos' => count($r->photos ?? []),
            'has_voice' => (bool) $r->voice_path,
            'district' => $r->district,
            'upazila' => $r->upazila,
            'can_verify' => $r->status === 'pending' && $r->isVerifiableBy($viewer),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
