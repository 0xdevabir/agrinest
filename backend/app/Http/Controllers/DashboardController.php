<?php

namespace App\Http\Controllers;

use App\Models\FarmerClaim;
use App\Models\Field;
use App\Models\Scan;
use App\Models\User;
use App\Services\Agronomy;
use App\Services\Game;
use App\Services\Presenter;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /** Without ?per_page the officer gets the whole district (the map needs it), up to this many. */
    private const OFFICER_MAX_FIELDS = 2000;

    public function __construct(private Presenter $present) {}

    /** Harvested seasons, eager-loaded so yield estimates for a list of fields cost one query. */
    public static function harvestedCycles(): array
    {
        return ['cycles' => fn ($q) => $q->where('status', 'harvested')->whereNotNull('actual_yield_kg')];
    }

    /** The farmer's game home: level, quests, land and everything they should notice. */
    public function farm(Request $request, Game $game, Agronomy $agronomy): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer'), 403);

        $fields = $user->fields()->with(['activeCycle', 'farmer'] + self::harvestedCycles())->orderBy('id')->get();
        $alerts = $fields->flatMap(fn ($f) => collect($agronomy->assessWeather($f->weather)['alerts'])
            ->map(fn ($a) => $a + ['field_id' => $f->id, 'field_name' => $f->name]))
            ->sortBy(fn ($a) => ['high' => 0, 'medium' => 1, 'low' => 2][$a['level']])
            ->values()->take(3);

        return response()->json([
            'level' => $game->level($user->xp),
            'quests' => $game->quests($user),
            'badges' => $game->badges($user),
            'fields' => $fields->map(fn ($f) => $this->present->field($f)),
            'alerts' => $alerts,
            'totals' => [
                'acres' => round($fields->sum('area_acres'), 2),
                'growing' => $fields->filter(fn ($f) => $f->activeCycle)->count(),
                'expected_kg' => $fields->filter(fn ($f) => $f->activeCycle)->sum(fn ($f) => $agronomy->estimateYield($f, $f->activeCycle)['mid_kg']),
            ],
            'claims' => $this->pendingClaimsFor($user),
        ]);
    }

    /**
     * The officer's district. Stats always cover the whole district. `fields` is the whole
     * district (capped) unless the client asks for pages with ?per_page=N&page=M, in which
     * case `meta` describes the page.
     */
    public function officer(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403);

        $base = fn (): Builder => Field::query()->visibleTo($user);
        $query = $base()->with('activeCycle', 'farmer')->orderBy('id');

        if ($request->filled('per_page')) {
            $page = $query->paginate(min(max($request->integer('per_page'), 1), 500));
            $fields = collect($page->items());
            $meta = ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'pages' => $page->lastPage()];
        } else {
            $fields = $query->limit(self::OFFICER_MAX_FIELDS)->get();
            $meta = ['page' => 1, 'per_page' => self::OFFICER_MAX_FIELDS, 'total' => $base()->count(), 'pages' => 1];
            $meta['truncated'] = $meta['total'] > $fields->count();
        }

        $counts = $base()->toBase()->selectRaw(
            "COUNT(*) as lands, COUNT(DISTINCT farmer_id) as farmers,
             SUM(CASE WHEN health_status IN ('urgent', 'treat') THEN 1 ELSE 0 END) as urgent,
             SUM(CASE WHEN weather_risk = 'high' THEN 1 ELSE 0 END) as weather_risk,
             SUM(CASE WHEN upazila IS NULL OR union_name IS NULL THEN 1 ELSE 0 END) as unplaced"
        )->first();

        return response()->json([
            'district' => $user->district,
            'area' => $user->officerAreaLabel(),
            'fields' => $fields->map(fn ($f) => $this->present->field($f))->values(),
            'meta' => $meta,
            'stats' => [
                'lands' => (int) $counts->lands,
                'farmers' => (int) $counts->farmers,
                'pending' => Scan::where('status', 'pending')->whereHas('field', fn ($q) => $q->visibleTo($user))->count(),
                'urgent' => (int) $counts->urgent,
                'weather_risk' => (int) $counts->weather_risk,
                // Land missing an upazila or union: only the district officer sees it.
                'unplaced' => (int) $counts->unplaced,
                'reviewed_today' => Scan::where('reviewed_by', $user->id)->whereDate('reviewed_at', today())->count(),
                'reviewed_week' => Scan::where('reviewed_by', $user->id)->where('reviewed_at', '>=', now()->subWeek())->count(),
            ],
        ]);
    }

    public function agent(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('agent'), 403);

        $fields = Field::query()->visibleTo($user)->with('activeCycle', 'farmer')->orderBy('id')->get();
        $due = $fields->filter(fn ($f) => ! $f->last_scan_at || $f->last_scan_at->lt(now()->subDays(7)))->values();
        $farmers = User::where('agent_id', $user->id)->withCount('fields')->orderBy('name')->get(['id', 'name', 'phone', 'village', 'district']);

        return response()->json([
            'fields' => $fields->map(fn ($f) => $this->present->field($f)),
            'visit_queue' => $due->map(fn ($f) => $this->present->field($f)),
            'farmers' => $farmers,
            'pending_claims' => FarmerClaim::where('agent_id', $user->id)->where('status', 'pending')->with('farmer:id,name,village')->latest()->get()
                ->map(fn ($c) => ['id' => $c->id, 'farmer' => ['id' => $c->farmer->id, 'name' => $c->farmer->name, 'village' => $c->farmer->village], 'created_at' => $c->created_at->toIso8601String()]),
            'stats' => [
                'farmers' => $farmers->count(),
                'lands' => $fields->count(),
                'due' => $due->count(),
                'scans_today' => Scan::where('submitted_by', $user->id)->whereDate('created_at', today())->count(),
            ],
        ]);
    }

    /**
     * Agents register farmers who have no smartphone. An existing farmer is never linked
     * silently: the agent sends a request and the farmer approves it in the app.
     */
    public function addFarmer(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('agent'), 403);

        $request->merge(['phone' => Phone::normalize($request->input('phone'))]);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => ['required', 'string', Phone::rule()],
            'village' => 'nullable|string|max:120',
            'upazila' => 'nullable|string|max:80',
            'union_name' => 'nullable|string|max:80',
        ], ['phone.regex' => __('agrinest.phone.invalid')]);

        $existing = User::where('phone', $data['phone'])->first();
        if ($existing) {
            abort_unless($existing->role === 'farmer', 409, __('agrinest.claim.phone_taken'));
            if ($existing->agent_id === $user->id) {
                return response()->json(['farmer' => $this->farmerOut($existing), 'linked' => true, 'pending' => false]);
            }
            abort_unless($existing->district === $user->district, 409, __('agrinest.claim.other_district'));
            abort_unless($existing->agent_id === null, 409, __('agrinest.claim.has_agent'));

            $claim = DB::transaction(function () use ($existing, $user) {
                User::whereKey($existing->id)->lockForUpdate()->first();

                return FarmerClaim::where('agent_id', $user->id)->where('farmer_id', $existing->id)->where('status', 'pending')->first()
                    ?? FarmerClaim::create(['agent_id' => $user->id, 'farmer_id' => $existing->id, 'status' => 'pending']);
            });

            // The phone the agent typed is not echoed back: the farmer has not agreed to anything yet.
            return response()->json([
                'farmer' => ['id' => $existing->id, 'name' => $existing->name],
                'linked' => false,
                'pending' => true,
                'claim_id' => $claim->id,
                'message' => __('agrinest.claim.sent'),
            ], 202);
        }

        // The farmer cannot sign in until a password is reset; the agent acts on their behalf.
        $farmer = User::create($data + [
            'role' => 'farmer',
            'district' => $user->district,
            'agent_id' => $user->id,
            'password' => bin2hex(random_bytes(16)),
        ]);

        return response()->json(['farmer' => $this->farmerOut($farmer), 'linked' => false, 'pending' => false], 201);
    }

    public function catalog(): JsonResponse
    {
        $crops = collect(config('agri.crops'))->map(fn ($c, $id) => [
            'id' => $id,
            'en' => $c['en'],
            'bn' => $c['bn'],
            'emoji' => $c['emoji'],
            'days' => $c['days'],
            'reference_price' => $c['price'],
        ])->values();

        // What an officer can diagnose when confirming or correcting a scan.
        $diseases = collect(config('agri.diseases'))->map(fn ($d, $id) => ['id' => $id, 'en' => $d['en'], 'bn' => $d['bn']])->values();

        return response()->json(['crops' => $crops, 'diseases' => $diseases]);
    }

    private function farmerOut(User $farmer): array
    {
        return $farmer->only(['id', 'name', 'phone', 'village', 'union_name', 'upazila', 'district']);
    }

    private function pendingClaimsFor(User $farmer): array
    {
        return FarmerClaimController::present(
            FarmerClaim::where('farmer_id', $farmer->id)->where('status', 'pending')->with('agent:id,name,phone,organization,district')->latest()->get()
        );
    }
}
