<?php

namespace App\Http\Controllers;

use App\Models\FarmerClaim;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The farmer's side of an agent's request to manage them. Every decision is audited by the model. */
class FarmerClaimController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer'), 403);

        $claims = FarmerClaim::where('farmer_id', $user->id)->with('agent:id,name,phone,organization,district')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest()->take(20)->get();

        return response()->json(['claims' => self::present($claims), 'agent_id' => $user->agent_id]);
    }

    public function approve(Request $request, FarmerClaim $claim): JsonResponse
    {
        return $this->decide($request, $claim, 'approved');
    }

    public function decline(Request $request, FarmerClaim $claim): JsonResponse
    {
        return $this->decide($request, $claim, 'declined');
    }

    /** @param Collection<int, FarmerClaim> $claims */
    public static function present(Collection $claims): array
    {
        // The farmer sees who is asking, including the agent's phone, so they can check before agreeing.
        return $claims->map(fn (FarmerClaim $c) => [
            'id' => $c->id,
            'status' => $c->status,
            'agent' => ['id' => $c->agent->id, 'name' => $c->agent->name, 'phone' => $c->agent->phone, 'organization' => $c->agent->organization, 'district' => $c->agent->district],
            'created_at' => $c->created_at->toIso8601String(),
            'decided_at' => $c->decided_at?->toIso8601String(),
        ])->values()->all();
    }

    private function decide(Request $request, FarmerClaim $claim, string $status): JsonResponse
    {
        $user = $request->user();
        abort_unless($claim->farmer_id === $user->id, 403);

        DB::transaction(function () use ($claim, $user, $status) {
            $farmer = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked = FarmerClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending', 409, __('agrinest.claim.closed'));

            if ($status === 'approved') {
                abort_unless($farmer->agent_id === null || $farmer->agent_id === $locked->agent_id, 409, __('agrinest.claim.has_agent'));
                $locked->update(['status' => 'approved', 'decided_at' => now()]);
                $farmer->update(['agent_id' => $locked->agent_id]);
                // One agent at a time: the other open requests are closed, each one audited.
                FarmerClaim::where('farmer_id', $farmer->id)->where('status', 'pending')->whereKeyNot($locked->id)
                    ->lockForUpdate()->get()->each(fn ($c) => $c->update(['status' => 'cancelled', 'decided_at' => now()]));
            } else {
                $locked->update(['status' => 'declined', 'decided_at' => now()]);
            }
        });

        $claim->refresh()->load('agent:id,name,phone,organization,district');

        return response()->json(['claim' => self::present(collect([$claim]))[0], 'agent_id' => $user->fresh()->agent_id]);
    }
}
