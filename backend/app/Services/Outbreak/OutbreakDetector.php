<?php

namespace App\Services\Outbreak;

use App\Models\Field;
use App\Models\Outbreak;
use App\Models\OutbreakAlert;
use App\Models\Scan;
use App\Services\Audit;
use App\Services\Sms\SmsNotifier;
use App\Support\Bangla;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds disease outbreaks among recent scans, keeps the `outbreaks` table in step with them, and
 * warns nearby farmers growing the same crop (once per outbreak, in-app + SMS with consent).
 *
 * Run by the scheduler every 30 minutes and after every officer verdict (DetectOutbreaks job).
 */
class OutbreakDetector
{
    public function __construct(
        private SpaceTimeClusterer $clusterer,
        private OutbreakRisk $risk,
        private SmsNotifier $sms,
        private Audit $audit,
    ) {}

    /** Runs one detection pass unless another is already running. */
    public function run(): array
    {
        if (! config('outbreak.enabled', true)) {
            return ['skipped' => 'disabled'];
        }
        $lock = Cache::lock('outbreak:detect', 120);
        if (! $lock->get()) {
            return ['skipped' => 'locked'];
        }
        try {
            return $this->detect();
        } finally {
            $lock->release();
        }
    }

    /** @return array{detected: int, updated: int, resolved: int, alerted: int, active: int} */
    public function detect(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $cfg = config('outbreak.cluster');
        $eps = (float) $cfg['radius_km'];
        $window = (int) $cfg['window_days'] * 86400;
        $since = $now->copy()->subSeconds($window);
        $summary = ['detected' => 0, 'updated' => 0, 'resolved' => 0, 'alerted' => 0, 'active' => 0];

        foreach (config('outbreak.diseases', []) as $id => $disease) {
            $cases = $this->cases($disease, $since);
            $points = $cases->map(fn ($c) => ['lat' => $c['lat'], 'lng' => $c['lng'], 'weight' => $c['weight'], 't' => $c['t']])->all();
            $groups = $this->clusterer->cluster($points, $eps, (float) $cfg['min_cases'], $window);

            $open = Outbreak::active()->where('disease', $id)->get()->keyBy('id');
            $matched = [];
            foreach ($groups as $idx) {
                $members = $cases->only($idx)->values();
                $props = $this->describe($members, $now, $window);
                if ($props['weighted_cases'] < (float) $cfg['min_cases'] || $props['verified_count'] < (int) $cfg['min_verified']) {
                    continue; // the AI alone never raises an alarm
                }
                $existing = $this->match($open->except($matched), $props, $eps);
                $before = $existing?->case_count;
                $outbreak = $this->save($id, $disease, $existing, $props, $now);
                $existing ? $summary['updated']++ : $summary['detected']++;
                if ($existing) {
                    $matched[] = $existing->id;
                }

                $grew = $before === null || $props['case_count'] > $before;
                if ($grew && config('outbreak.alerts.enabled', true)) {
                    $summary['alerted'] += $this->alert($outbreak, $disease, $members);
                }
            }

            foreach ($open->except($matched) as $gone) {
                $gone->forceFill(['status' => 'resolved', 'resolved_at' => $now, 'trend' => 'declining'])->saveQuietly();
                $this->audit->record('outbreak.resolved', $gone, ['case_count' => $gone->case_count], ['actor' => null]);
                $summary['resolved']++;
            }
        }

        OutbreakRisk::bump();
        $this->risk->refreshOutbreaks();
        $summary['active'] = Outbreak::active()->count();

        return $summary;
    }

    /**
     * One case per field: officer-confirmed (weight 1) or a confident pending AI result (lower weight).
     *
     * @return Collection<int, array{field_id: int, farmer_id: int, lat: float, lng: float, weight: float, verified: bool, t: int, scan_ids: list<int>, district: ?string, upazila: ?string}>
     */
    private function cases(array $disease, CarbonInterface $since): Collection
    {
        $cfg = config('outbreak.cluster');
        $scans = Scan::query()
            ->where('created_at', '>=', $since)
            // The officer's diagnosis wins; the AI label counts only where the officer gave none.
            ->where(fn ($q) => $q->whereIn('officer_label', $disease['labels'])
                ->orWhere(fn ($q) => $q->whereNull('officer_label')->whereIn('ai->label', $disease['labels'])))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'reviewed')->whereIn('verdict', ['watch', 'treat', 'urgent']))
                ->orWhereIn('status', ['pending', 'needs_officer']))
            ->with('field:id,farmer_id,lat,lng,boundary,district,upazila')
            ->get(['id', 'field_id', 'status', 'verdict', 'ai', 'created_at']);

        $byField = [];
        foreach ($scans as $scan) {
            $verified = $scan->status === 'reviewed';
            // Confidence is compared here, not in SQL, so text-vs-number JSON quirks differ by no driver.
            if (! $verified && (float) ($scan->ai['confidence'] ?? 0) < (float) $cfg['ai_min_confidence']) {
                continue;
            }
            if (! $scan->field) {
                continue;
            }
            $weight = $verified ? (float) $cfg['verified_weight'] : (float) $cfg['ai_weight'];
            $c = &$byField[$scan->field_id];
            if (! isset($c)) {
                [$lat, $lng] = DiseaseWeather::centroid($scan->field);
                $c = ['field_id' => $scan->field_id, 'farmer_id' => $scan->field->farmer_id, 'lat' => $lat, 'lng' => $lng, 'weight' => 0.0, 'verified' => false,
                    't' => 0, 'scan_ids' => [], 'district' => $scan->field->district, 'upazila' => $scan->field->upazila];
            }
            $c['weight'] = max($c['weight'], $weight);
            $c['verified'] = $c['verified'] || $verified;
            $c['t'] = max($c['t'], $scan->created_at->getTimestamp());
            $c['scan_ids'][] = $scan->id;
            unset($c);
        }

        return collect(array_values($byField));
    }

    private function describe(Collection $members, CarbonInterface $now, int $window): array
    {
        $w = $members->sum('weight');
        $lat = $members->sum(fn ($c) => $c['lat'] * $c['weight']) / $w;
        $lng = $members->sum(fn ($c) => $c['lng'] * $c['weight']) / $w;
        $radius = max(1.0, $members->max(fn ($c) => SpaceTimeClusterer::km($lat, $lng, $c['lat'], $c['lng'])));
        $half = $now->getTimestamp() - intdiv($window, 2);
        $mode = fn (string $k) => $members->pluck($k)->filter()->countBy()->sortDesc()->keys()->first();
        $scanIds = $members->pluck('scan_ids')->flatten()->map(fn ($v) => (int) $v)->sort()->values()->all();

        return [
            'center_lat' => round($lat, 7),
            'center_lng' => round($lng, 7),
            'radius_km' => round($radius, 2),
            'case_count' => $members->count(),
            'verified_count' => $members->where('verified', true)->count(),
            'weighted_cases' => round($w, 2),
            'scan_ids' => $scanIds,
            'first_seen_at' => $now->copy()->setTimestamp($members->min('t')),
            'last_seen_at' => $now->copy()->setTimestamp($members->max('t')),
            'district' => $mode('district'),
            'upazila' => $mode('upazila'),
            'recent' => $members->where('t', '>=', $half)->count(),
            'earlier' => $members->where('t', '<', $half)->count(),
        ];
    }

    /** The open outbreak this cluster continues: shares a scan, else its centre is within reach. */
    private function match(Collection $open, array $props, float $eps): ?Outbreak
    {
        $byScan = $open->first(fn (Outbreak $o) => array_intersect($o->scan_ids ?? [], $props['scan_ids']) !== []);
        if ($byScan) {
            return $byScan;
        }

        return $open
            ->map(fn (Outbreak $o) => [$o, SpaceTimeClusterer::km($o->center_lat, $o->center_lng, $props['center_lat'], $props['center_lng']), max($o->radius_km, $eps)])
            ->filter(fn ($x) => $x[1] <= $x[2])
            ->sortBy(fn ($x) => $x[1])
            ->map(fn ($x) => $x[0])
            ->first();
    }

    private function save(string $id, array $disease, ?Outbreak $existing, array $props, CarbonInterface $now): Outbreak
    {
        ['recent' => $recent, 'earlier' => $earlier] = $props;
        unset($props['recent'], $props['earlier']);

        if (! $existing) {
            $outbreak = Outbreak::create($props + ['disease' => $id, 'crop' => $disease['crop'], 'status' => 'active', 'trend' => 'new']);
            $this->audit->record('outbreak.detected', $outbreak, ['after' => $this->auditable($outbreak)], ['actor' => null]);

            return $outbreak;
        }

        $before = $existing->case_count;
        $trend = match (true) {
            $existing->created_at && $existing->created_at->gt($now->copy()->subDay()) => 'new',
            $props['case_count'] > $before => 'growing',
            $props['case_count'] < $before => 'declining',
            $recent > $earlier => 'growing',
            $recent < $earlier => 'declining',
            default => 'stable',
        };
        // The first sighting is history: a cluster that loses its oldest scans keeps its start date.
        $props['first_seen_at'] = min($existing->first_seen_at, $props['first_seen_at']);
        $existing->forceFill($props + ['trend' => $trend]);
        $existing->saveQuietly();
        if ($props['case_count'] !== $before) {
            $this->audit->record($props['case_count'] > $before ? 'outbreak.grew' : 'outbreak.shrank', $existing,
                ['before' => ['case_count' => $before], 'after' => ['case_count' => $props['case_count'], 'verified_count' => $props['verified_count']]], ['actor' => null]);
        }

        return $existing;
    }

    private function auditable(Outbreak $o): array
    {
        return $o->only(['disease', 'crop', 'district', 'upazila', 'case_count', 'verified_count', 'weighted_cases', 'radius_km']);
    }

    /**
     * Warns every farmer with an active field of the same crop within the outbreak's radius plus a
     * buffer, once per outbreak. Case farmers are skipped: they scanned it themselves.
     */
    private function alert(Outbreak $outbreak, array $disease, Collection $members): int
    {
        $reach = $outbreak->radius_km + (float) config('outbreak.alerts.buffer_km', 1);
        [$minLat, $maxLat, $minLng, $maxLng] = SpaceTimeClusterer::box($outbreak->center_lat, $outbreak->center_lng, $reach);
        $caseFarmers = $members->pluck('farmer_id')->unique()->all();
        $already = OutbreakAlert::where('outbreak_id', $outbreak->id)->pluck('user_id')->flip();

        $fields = Field::query()
            ->whereBetween('lat', [$minLat, $maxLat])
            ->whereBetween('lng', [$minLng, $maxLng])
            ->whereNotIn('farmer_id', $caseFarmers)
            ->whereHas('cycles', fn ($q) => $q->where('status', 'active')->where('crop', $outbreak->crop))
            ->whereHas('farmer', fn ($q) => $q->where('role', 'farmer'))
            ->with('farmer')
            ->get(['id', 'farmer_id', 'name', 'lat', 'lng', 'boundary']);

        // Nearest qualifying field per farmer, measured to the nearest case.
        $nearest = [];
        foreach ($fields as $field) {
            if ($already->has($field->farmer_id)) {
                continue;
            }
            [$lat, $lng] = DiseaseWeather::centroid($field);
            if (SpaceTimeClusterer::km($lat, $lng, $outbreak->center_lat, $outbreak->center_lng) > $reach) {
                continue;
            }
            $km = $members->min(fn ($c) => SpaceTimeClusterer::km($lat, $lng, $c['lat'], $c['lng']));
            if (! isset($nearest[$field->farmer_id]) || $km < $nearest[$field->farmer_id][1]) {
                $nearest[$field->farmer_id] = [$field, $km];
            }
        }

        $sent = [];
        foreach ($nearest as $farmerId => [$field, $km]) {
            try {
                $alert = DB::transaction(fn () => OutbreakAlert::create([
                    'outbreak_id' => $outbreak->id,
                    'user_id' => $farmerId,
                    'field_id' => $field->id,
                    'distance_km' => round($km, 2),
                    'case_count' => $outbreak->case_count,
                ]));
            } catch (UniqueConstraintViolationException) {
                continue; // a concurrent run warned this farmer already
            }
            $log = $this->sms->notify($field->farmer, (string) config('outbreak.alerts.sms_template', 'outbreak_nearby'), [
                'km' => Bangla::digits((int) max(1, ceil($km))),
                'disease' => $disease['bn'],
            ]);
            if ($log) {
                $alert->forceFill(['sms_log_id' => $log->id])->save();
            }
            $sent[] = $farmerId;
        }

        if ($sent) {
            $this->audit->record('outbreak.alerted', $outbreak, ['user_ids' => $sent, 'count' => count($sent), 'case_count' => $outbreak->case_count], ['actor' => null]);
        }

        return count($sent);
    }
}
