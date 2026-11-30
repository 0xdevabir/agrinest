<?php

namespace App\Http\Controllers;

use App\Models\Field;
use App\Models\Outbreak;
use App\Models\OutbreakAlert;
use App\Models\Scan;
use App\Models\User;
use App\Services\Outbreak\OutbreakRisk;
use App\Support\Bangla;
use App\Support\Districts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Outbreak Radar API. Privacy (hard rule 7): every outbreak is shown as a blurred circle around a
 * centre rounded to config('outbreak.privacy.round_deg'), with district/upazila names only. Field
 * ids, names and positions appear only for an officer, only for outbreaks in their own district, and
 * only for fields Field::visibleTo() already lets them see. Farmer names are never returned.
 */
class OutbreakController extends Controller
{
    public function __construct(private OutbreakRisk $risk) {}

    /** GET /api/outbreaks?district=&status=active|all */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $district = Districts::normalize($request->query('district')) ?? ($request->filled('district') ? '__none__' : null);

        $outbreaks = Outbreak::query()
            ->when($request->query('status') !== 'all', fn ($q) => $q->where('status', 'active'), fn ($q) => $q->where(fn ($q) => $q->where('status', 'active')->orWhere('resolved_at', '>=', now()->subDays(14))))
            ->when($district, fn ($q) => $q->where('district', $district))
            ->orderByDesc('risk_score')->orderByDesc('case_count')
            ->limit(200)->get();

        $cases = $this->officerCases($user, $outbreaks);

        return response()->json([
            'outbreaks' => $outbreaks->map(fn ($o) => $this->present($o, $cases[$o->id] ?? null))->values(),
            'districts' => $outbreaks->where('status', 'active')->groupBy('district')->map(fn (Collection $g, $d) => [
                'district' => $d,
                'district_bn' => Bangla::district($d),
                'outbreaks' => $g->count(),
                'cases' => (int) $g->sum('case_count'),
                'verified' => (int) $g->sum('verified_count'),
                'level' => $g->sortByDesc('risk_score')->first()->risk_level,
            ])->sortByDesc('cases')->values(),
            'config' => $this->publicConfig(),
        ]);
    }

    /** GET /api/outbreaks/risk?district= : the 5-day risk forecast per district (also the per-district summary). */
    public function risk(Request $request): JsonResponse
    {
        $district = $request->filled('district') ? (Districts::normalize($request->query('district')) ?? '__none__') : null;
        $rows = $this->risk->forecast($district);

        return response()->json([
            'days' => (int) config('outbreak.risk.forecast_days', 5),
            'districts' => $rows,
            'weather_cached' => collect($rows)->contains('weather_cached', true),
            'levels' => config('outbreak.risk_levels'),
        ]);
    }

    /** GET /api/outbreaks/nearby : the outbreaks this farmer was warned about, with their own field. */
    public function nearby(Request $request): JsonResponse
    {
        $user = $request->user();
        $alerts = OutbreakAlert::query()
            ->where('user_id', $user->id)
            ->whereHas('outbreak', fn ($q) => $q->where('status', 'active'))
            ->with(['outbreak', 'field:id,name'])
            ->latest('id')->limit(20)->get();

        return response()->json([
            'outbreaks' => $alerts->map(fn (OutbreakAlert $a) => $this->present($a->outbreak) + [
                'my_field' => $a->field ? ['id' => $a->field->id, 'name' => $a->field->name] : null,
                'distance_km' => (int) max(1, ceil($a->distance_km)),
                'alerted_at' => $a->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    /** GET /api/outbreaks/{outbreak} */
    public function show(Request $request, Outbreak $outbreak): JsonResponse
    {
        $cases = $this->officerCases($request->user(), collect([$outbreak]));

        return response()->json(['outbreak' => $this->present($outbreak, $cases[$outbreak->id] ?? null)]);
    }

    /**
     * For an officer: the case fields of outbreaks in their own district that they may already see.
     * One query for all outbreaks (no N+1).
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function officerCases(User $user, Collection $outbreaks): array
    {
        if ($user->role !== 'officer' || ! $user->district) {
            return [];
        }
        $own = $outbreaks->where('district', $user->district);
        $scanIds = $own->pluck('scan_ids')->flatten()->unique()->values();
        if ($scanIds->isEmpty()) {
            return [];
        }
        $scans = Scan::query()->whereIn('id', $scanIds)
            ->whereIn('field_id', Field::query()->visibleTo($user)->select('id'))
            ->with('field:id,name,lat,lng,upazila')
            ->get(['id', 'field_id', 'status', 'verdict', 'created_at'])
            ->keyBy('id');

        $out = [];
        foreach ($own as $o) {
            $out[$o->id] = collect($o->scan_ids ?? [])->map(fn ($id) => $scans->get($id))->filter()
                ->groupBy('field_id')
                ->map(fn (Collection $s) => [
                    'field_id' => $s->first()->field->id,
                    'field_name' => $s->first()->field->name,
                    'lat' => $s->first()->field->lat,
                    'lng' => $s->first()->field->lng,
                    'upazila' => $s->first()->field->upazila,
                    'verified' => $s->contains('status', 'reviewed'),
                    'scan_ids' => $s->pluck('id')->values(),
                    'last_scan_at' => $s->max('created_at')?->toIso8601String(),
                ])->values()->all();
        }

        return $out;
    }

    private function present(Outbreak $o, ?array $cases = null): array
    {
        $p = config('outbreak.privacy');
        $round = (float) $p['round_deg'];
        $disease = config("outbreak.diseases.{$o->disease}", []);
        $level = config("outbreak.risk_levels.{$o->risk_level}", []);

        $row = [
            'id' => $o->id,
            'disease' => $o->disease,
            'disease_bn' => $disease['bn'] ?? $o->disease,
            'disease_en' => $disease['en'] ?? $o->disease,
            'crop' => $o->crop,
            'crop_bn' => config("agri.crops.{$o->crop}.bn", $o->crop),
            'crop_en' => config("agri.crops.{$o->crop}.en", $o->crop),
            'district' => $o->district,
            'district_bn' => Bangla::district($o->district),
            'upazila' => $o->upazila,
            'case_count' => $o->case_count,
            'verified_count' => $o->verified_count,
            // Rounded centre + a radius padded to cover the rounding: never a single farm.
            'center' => ['lat' => round(round($o->center_lat / $round) * $round, 4), 'lng' => round(round($o->center_lng / $round) * $round, 4)],
            'radius_km' => round(max((float) $p['min_radius_km'], $o->radius_km + (float) $p['blur_km']), 1),
            'first_seen_at' => $o->first_seen_at?->toIso8601String(),
            'last_seen_at' => $o->last_seen_at?->toIso8601String(),
            'trend' => $o->trend,
            'status' => $o->status,
            'risk' => [
                'score' => $o->risk_score,
                'level' => $o->risk_level,
                'level_bn' => $level['bn'] ?? $o->risk_level,
                'level_en' => $level['en'] ?? $o->risk_level,
                'favourability' => $o->favourability,
                'why_bn' => $o->why_bn,
                'why_en' => $o->why_en,
                'weather_cached' => $o->weather_cached,
            ],
            // Hard rule 6: cite BRRI/DAE, send to the officer, never a dose.
            'advice_bn' => 'পাতা ও শিষ পরীক্ষা করুন, সন্দেহ হলে অ্যাপে স্ক্যান করুন। দমন ব্যবস্থার জন্য BRRI/DAE-এর নির্দেশনা মেনে চলুন এবং স্থানীয় উপসহকারী কৃষি কর্মকর্তার সাথে নিশ্চিত হয়ে নিন।',
            'advice_en' => 'Check leaves and panicles and scan in the app if in doubt. Follow BRRI/DAE guidance for control and confirm with your local agriculture officer first.',
        ];
        if ($cases !== null) {
            $row['cases'] = $cases;
        }

        return $row;
    }

    private function publicConfig(): array
    {
        return [
            'radius_km' => (float) config('outbreak.cluster.radius_km'),
            'window_days' => (int) config('outbreak.cluster.window_days'),
            'min_cases' => (float) config('outbreak.cluster.min_cases'),
        ];
    }
}
