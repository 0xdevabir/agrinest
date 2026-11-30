<?php

namespace App\Services\Disaster;

use App\Models\DamageReport;
use App\Models\DisasterEvent;
use Illuminate\Support\Facades\DB;

/**
 * Per-event totals by district → upazila → crop, for DAE relief and insurers. Aggregates stop at
 * upazila level: no farmer, field or phone appears here. Rejected reports count nowhere except
 * the `rejected` tally; "verified" means approved or adjusted by the district's officer.
 */
class DisasterSummary
{
    private const ACRES_PER_HA = 2.47105;

    public function build(DisasterEvent $event, ?string $onlyDistrict = null): array
    {
        $base = fn () => DamageReport::query()->where('disaster_event_id', $event->id)
            ->when($onlyDistrict, fn ($q) => $q->where('district', $onlyDistrict));

        $rows = $base()
            ->selectRaw("district, upazila, crop, status, COUNT(*) as reports, SUM(area_acres) as acres, SUM(loss_kg) as claimed_kg, SUM(loss_bdt) as claimed_bdt, SUM(COALESCE(verified_loss_kg, 0)) as verified_kg, SUM(COALESCE(verified_loss_bdt, 0)) as verified_bdt")
            ->groupBy('district', 'upazila', 'crop', 'status')
            ->get();

        $farmers = fn (array $group) => $base()->where('status', '!=', 'rejected')
            ->select(array_merge($group, [DB::raw('COUNT(DISTINCT farmer_id) as n')]))
            ->when($group, fn ($q) => $q->groupBy($group))
            ->get();
        $byUpazila = $farmers(['district', 'upazila'])->mapWithKeys(fn ($r) => [$this->key($r->district, $r->upazila) => (int) $r->n]);
        $byDistrict = $farmers(['district'])->mapWithKeys(fn ($r) => [$this->key($r->district) => (int) $r->n]);
        $total = (int) ($farmers([])->first()->n ?? 0);

        $totals = $this->blank() + ['farmers' => $total];
        $districts = [];
        $crops = [];

        foreach ($rows as $r) {
            $d = $this->key($r->district);
            $u = $this->key($r->district, $r->upazila);
            $districts[$d] ??= ['district' => $r->district ?? '—', 'farmers' => $byDistrict[$d] ?? 0] + $this->blank() + ['upazilas' => []];
            $districts[$d]['upazilas'][$u] ??= ['upazila' => $r->upazila ?? '—', 'farmers' => $byUpazila[$u] ?? 0] + $this->blank() + ['crops' => []];
            $districts[$d]['upazilas'][$u]['crops'][$r->crop] ??= $this->crop($r->crop);
            $crops[$r->crop] ??= $this->crop($r->crop);

            $this->add($totals, $r);
            $this->add($districts[$d], $r);
            $this->add($districts[$d]['upazilas'][$u], $r);
            $this->add($districts[$d]['upazilas'][$u]['crops'][$r->crop], $r);
            $this->add($crops[$r->crop], $r);
        }

        $districts = collect($districts)->sortByDesc('verified_loss_bdt')->map(function ($d) {
            $d['upazilas'] = collect($d['upazilas'])->sortByDesc('verified_loss_bdt')
                ->map(fn ($u) => $this->round(['crops' => collect($u['crops'])->sortByDesc('verified_loss_bdt')->map(fn ($c) => $this->round($c))->values()->all()] + $u))
                ->values()->all();

            return $this->round($d);
        })->values()->all();

        return [
            'event_id' => $event->id,
            'scope' => $onlyDistrict ?? 'national',
            'totals' => $this->round($totals),
            'districts' => $districts,
            'crops' => collect($crops)->sortByDesc('verified_loss_bdt')->map(fn ($c) => $this->round($c))->values()->all(),
        ];
    }

    private function key(?string $district, ?string $upazila = null): string
    {
        return ($district ?? '—').'|'.($upazila ?? '—');
    }

    private function blank(): array
    {
        return [
            'reports' => 0, 'pending' => 0, 'verified' => 0, 'rejected' => 0,
            'hectares' => 0.0, 'verified_hectares' => 0.0,
            'claimed_loss_kg' => 0, 'claimed_loss_bdt' => 0.0,
            'verified_loss_kg' => 0, 'verified_loss_tonnes' => 0.0, 'verified_loss_bdt' => 0.0,
        ];
    }

    private function crop(string $id): array
    {
        $c = config("agri.crops.$id") ?? [];

        return ['crop' => $id, 'en' => $c['en'] ?? $id, 'bn' => $c['bn'] ?? $id] + $this->blank();
    }

    private function add(array &$into, object $r): void
    {
        $n = (int) $r->reports;
        $into['reports'] += $n;
        if ($r->status === 'rejected') {
            $into['rejected'] += $n;

            return;
        }
        $ha = (float) $r->acres / self::ACRES_PER_HA;
        $into['hectares'] += $ha;
        $into['claimed_loss_kg'] += (int) $r->claimed_kg;
        $into['claimed_loss_bdt'] += (float) $r->claimed_bdt;
        if ($r->status === 'pending') {
            $into['pending'] += $n;

            return;
        }
        $into['verified'] += $n;
        $into['verified_hectares'] += $ha;
        $into['verified_loss_kg'] += (int) $r->verified_kg;
        $into['verified_loss_bdt'] += (float) $r->verified_bdt;
    }

    private function round(array $row): array
    {
        $row['hectares'] = round($row['hectares'], 2);
        $row['verified_hectares'] = round($row['verified_hectares'], 2);
        $row['claimed_loss_bdt'] = round($row['claimed_loss_bdt'], 2);
        $row['verified_loss_bdt'] = round($row['verified_loss_bdt'], 2);
        $row['verified_loss_tonnes'] = round($row['verified_loss_kg'] / 1000, 2);

        return $row;
    }
}
