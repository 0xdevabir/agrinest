<?php

namespace App\Services\Passport;

use App\Models\CropCycle;
use App\Models\Field;
use App\Models\Guidance;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\Scan;
use App\Models\User;
use App\Services\FarmLedger;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the Krishi Passport for one farmer from the shared field record.
 *
 * Privacy by construction: the phone number and village are never read into the payload;
 * coordinates and field boundaries appear only when the scope includes the map. A fixed number
 * of queries per farmer (no N+1).
 */
class PassportBuilder
{
    private const ACRES_PER_HA = 2.47105;

    private const DECIMAL_PER_BIGHA = 33; // standard Bangladesh bigha

    public function __construct(private ReliabilityScore $score) {}

    /**
     * @param  string  $scope  summary | summary_map
     * @param  array|null  $share  {purpose, expires_at} when this is a shared snapshot
     */
    public function build(User $farmer, string $scope = 'summary', ?array $share = null): array
    {
        $withMap = $scope === 'summary_map';
        $fields = Field::query()->where('farmer_id', $farmer->id)->with('cycles')->orderBy('id')->get();
        $fieldIds = $fields->pluck('id');
        $scans = Scan::query()->whereIn('field_id', $fieldIds)->with('reviewer:id,name,role,organization')
            ->get(['id', 'field_id', 'status', 'verdict', 'reviewed_by', 'reviewed_at', 'created_at']);
        $guidance = Guidance::query()->whereIn('field_id', $fieldIds)->get(['id', 'field_id', 'scan_id', 'officer_id', 'done_at', 'created_at']);
        $deals = Offer::query()->where('farmer_id', $farmer->id)->where('status', 'accepted')->get(['id', 'quantity_kg', 'price_per_kg', 'updated_at']);
        $listings = Listing::query()->where('farmer_id', $farmer->id)->get(['id', 'status']);
        $agent = $farmer->agent_id ? User::query()->find($farmer->agent_id, ['id', 'name', 'role']) : null;
        $baselines = $this->districtBaselines($farmer);

        $cycles = $fields->flatMap(fn (Field $f) => $f->cycles->map(fn (CropCycle $c) => [$f, $c]))
            ->sortBy(fn ($pair) => $pair[1]->sown_on)->values();

        // ---- history -------------------------------------------------------------------------
        $history = [];
        $ratios = [];
        foreach ($cycles as [$field, $cycle]) {
            $crop = config("agri.crops.{$cycle->crop}") ?? ['en' => $cycle->crop, 'bn' => $cycle->crop, 't_per_ha' => null];
            $ha = $field->area_acres / self::ACRES_PER_HA;
            [$kgHa, $source] = $baselines[$cycle->crop] ?? [isset($crop['t_per_ha']) ? $crop['t_per_ha'] * 1000 : null, 'national'];
            $estimate = $kgHa ? (int) round($kgHa * $ha) : null;
            $ratio = ($cycle->status === 'harvested' && $cycle->actual_yield_kg && $estimate) ? round($cycle->actual_yield_kg / $estimate, 2) : null;
            if ($ratio !== null) {
                $ratios[] = $ratio;
            }
            $history[] = [
                'crop' => $cycle->crop,
                'name' => ['bn' => $crop['bn'], 'en' => $crop['en']],
                'variety' => $cycle->variety,
                'season' => self::season($cycle->sown_on),
                'sown_on' => $cycle->sown_on->toDateString(),
                'harvested_on' => $cycle->harvested_on?->toDateString(),
                'status' => $cycle->status,
                'area_decimal' => round($field->area_acres * 100, 1),
                'actual_kg' => $cycle->actual_yield_kg !== null ? (int) round($cycle->actual_yield_kg) : null,
                'estimate_kg' => $estimate,
                'baseline' => $source,
                'ratio' => $ratio,
            ];
        }
        $harvested = collect($history)->where('status', 'harvested');

        // ---- care ----------------------------------------------------------------------------
        $scansById = $scans->keyBy('id');
        $guidanceFacts = $guidance->whereNotNull('scan_id')->map(function (Guidance $g) use ($scansById) {
            $scan = $scansById->get($g->scan_id);
            $days = ($g->done_at && $scan) ? max(0, round($scan->created_at->diffInHours($g->done_at) / 24, 1)) : null;

            return ['done' => $g->done_at !== null, 'days' => $days];
        })->values()->all();
        $reviewed = $scans->where('status', 'reviewed');
        $doneDays = array_values(array_filter(array_column($guidanceFacts, 'days'), fn ($d) => $d !== null));
        $guidanceDone = $guidance->whereNotNull('done_at')->count();
        $verdicts = $reviewed->countBy('verdict')->sortKeys()->all();

        // ---- market --------------------------------------------------------------------------
        $volume = $deals->sum('quantity_kg');
        $taka = $deals->sum(fn ($o) => $o->quantity_kg * $o->price_per_kg);

        // ---- verified by ---------------------------------------------------------------------
        $officers = $reviewed->filter(fn ($s) => $s->reviewer)->groupBy('reviewed_by')
            ->map(fn (Collection $g) => ['name' => $g->first()->reviewer->name, 'organization' => $g->first()->reviewer->organization, 'reviews' => $g->count()])
            ->sortByDesc('reviews')->take(3)->values()->all();

        // ---- land ----------------------------------------------------------------------------
        $acres = (float) $fields->sum('area_acres');
        $seasons = collect($history)->groupBy(fn ($h) => $h['season']['id'])
            ->map(fn (Collection $g) => $g->first()['season'] + ['crops' => $g->pluck('crop')->unique()->values()->all()])
            ->values()->all();

        $score = $this->score->compute([
            'has_location' => (bool) ($farmer->district && $farmer->upazila),
            'fields_mapped' => $fields->filter(fn ($f) => ! empty($f->boundary))->count(),
            'fields_with_cycles' => $fields->filter(fn ($f) => $f->cycles->isNotEmpty())->count(),
            'harvested' => $harvested->count(),
            'harvested_with_yield' => $harvested->whereNotNull('actual_kg')->count(),
            'scans' => $scans->count(),
            'has_verifier' => $agent !== null || $officers !== [],
            'harvested_seasons' => $harvested->pluck('season.id')->unique()->count(),
            'yield_ratios' => $ratios,
            'guidance' => $guidanceFacts,
            'scans_reviewed' => $reviewed->count(),
            'deals_completed' => $deals->count(),
            'listings_withdrawn' => $listings->where('status', 'closed')->count(),
        ]);

        return [
            'version' => config('passport.version'),
            'issuer' => 'AgriNest',
            'generated_at' => now()->toIso8601String(),
            'scope' => $scope,
            'share' => $share,
            'demo' => (bool) $farmer->is_demo,
            'farmer' => [
                'name' => $farmer->name,
                'district' => $farmer->district,
                'upazila' => $farmer->upazila,
                'member_since' => $farmer->created_at?->format('Y-m'),
                'verified_by' => [
                    'agent' => $agent ? ['name' => $agent->name] : null,
                    'officers' => $officers,
                ],
            ],
            'land' => [
                'fields' => $fields->count(),
                'area' => [
                    'acres' => round($acres, 2),
                    'decimal' => round($acres * 100, 1),
                    'bigha' => round($acres * 100 / self::DECIMAL_PER_BIGHA, 2),
                    'hectare' => round($acres / self::ACRES_PER_HA, 2),
                ],
                'seasons' => $seasons,
                'plots' => $fields->map(fn (Field $f) => array_filter([
                    'name' => $f->name,
                    'district' => $f->district,
                    'upazila' => $f->upazila,
                    'area_decimal' => round($f->area_acres * 100, 1),
                    'crops' => $f->cycles->pluck('crop')->unique()->values()->all(),
                    'map' => $withMap ? ['center' => ['lat' => round($f->lat, 5), 'lng' => round($f->lng, 5)], 'boundary' => $f->boundary] : null,
                ], fn ($v) => $v !== null))->values()->all(),
            ],
            'history' => [
                'cycles' => $history,
                'harvested' => $harvested->count(),
                'avg_ratio' => $ratios ? round(array_sum($ratios) / count($ratios), 2) : null,
            ],
            'care' => [
                'scans' => $scans->count(),
                'reviewed' => $reviewed->count(),
                'verdicts' => $verdicts,
                'guidance' => $guidance->count(),
                'guidance_done' => $guidanceDone,
                'guidance_done_pct' => $guidance->count() ? (int) round(100 * $guidanceDone / $guidance->count()) : null,
                'median_response_days' => $doneDays ? round(ReliabilityScore::median($doneDays), 1) : null,
            ],
            'market' => [
                'deals' => $deals->count(),
                'volume_kg' => (int) round($volume),
                'total_taka' => (int) round($taka),
                'listings_sold' => $listings->where('status', 'sold')->count(),
            ],
            // F2: only when the farmer keeps a diary; costs are self-reported, deal income is verified.
            'ledger' => app(FarmLedger::class)->passportFacts($farmer),
            'score' => $score,
            'disclaimer' => config('passport.disclaimer'),
        ];
    }

    /** Bangladesh's three cropping seasons, from the sowing month. */
    public static function season(CarbonInterface $sown): array
    {
        $m = $sown->month;
        $y = $sown->year;
        if ($m >= 10 || $m <= 2) {
            $start = $m >= 10 ? $y : $y - 1;
            $label = $start.'-'.substr((string) ($start + 1), 2);

            return ['id' => "rabi-$start", 'bn' => 'রবি '.Bn::digits($label), 'en' => "Rabi $label"];
        }
        if ($m <= 6) {
            return ['id' => "kharif1-$y", 'bn' => 'খরিফ-১ '.Bn::digits($y), 'en' => "Kharif-1 $y"];
        }

        return ['id' => "kharif2-$y", 'bn' => 'খরিফ-২ '.Bn::digits($y), 'en' => "Kharif-2 $y"];
    }

    /**
     * Average kg/ha per crop from other farmers' harvests in the same district (one query).
     * Crops with too few samples fall back to the national planning yield.
     *
     * @return array<string, array{0: float, 1: string}>
     */
    private function districtBaselines(User $farmer): array
    {
        if (! $farmer->district) {
            return [];
        }
        $min = (int) config('passport.baseline_min_samples', 3);

        return DB::table('crop_cycles')->join('fields', 'fields.id', '=', 'crop_cycles.field_id')
            ->where('fields.district', $farmer->district)
            ->where('fields.farmer_id', '!=', $farmer->id)
            ->where('crop_cycles.status', 'harvested')
            ->whereNotNull('crop_cycles.actual_yield_kg')
            ->where('fields.area_acres', '>', 0)
            ->groupBy('crop_cycles.crop')
            ->selectRaw('crop_cycles.crop as crop, count(*) as n, avg(crop_cycles.actual_yield_kg * '.self::ACRES_PER_HA.' / fields.area_acres) as kg_ha')
            ->get()
            ->filter(fn ($r) => (int) $r->n >= $min)
            ->mapWithKeys(fn ($r) => [$r->crop => [(float) $r->kg_ha, 'district']])
            ->all();
    }
}
