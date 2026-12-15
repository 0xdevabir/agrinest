<?php

namespace App\Http\Controllers;

use App\Jobs\SendBroadcast;
use App\Models\Broadcast;
use App\Services\BroadcastAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * G3: an officer sends one advisory to the farmers in their area, chosen by crop, union and risk.
 * Officers see how many farmers it reaches before sending (never who). Five a day per officer.
 */
class BroadcastController extends Controller
{
    private const PER_DAY = 5;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403);

        return response()->json(['broadcasts' => Broadcast::where('officer_id', $user->id)->latest('id')->limit(30)->get()
            ->map(fn ($b) => ['id' => $b->id, 'body' => $b->body, 'audience' => $b->audience['filters'] ?? [], 'recipients' => $b->recipients,
                'status' => $b->status, 'created_at' => $b->created_at->toIso8601String()]),
            'left_today' => max(0, self::PER_DAY - $this->sentToday($user->id)),
        ]);
    }

    public function preview(Request $request, BroadcastAudience $audience): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403);

        return response()->json(['recipients' => $audience->farmers($user, $this->filters($request))->count()]);
    }

    public function store(Request $request, BroadcastAudience $audience): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('officer'), 403);
        $filters = $this->filters($request);
        $body = $request->validate(['body' => 'required|string|min:10|max:300'])['body'];
        abort_if($this->sentToday($user->id) >= self::PER_DAY, 429, __('agrinest.broadcast.daily_limit', ['n' => self::PER_DAY]));

        $recipients = $audience->farmers($user, $filters)->count();
        abort_if($recipients === 0, 422, __('agrinest.broadcast.nobody'));

        $broadcast = Broadcast::create([
            'officer_id' => $user->id,
            'district' => $user->district,
            'audience' => ['filters' => $filters, 'area' => $user->officerAreaLabel()],
            'body' => trim($body),
            'recipients' => $recipients,
            'status' => 'sending',
        ]);
        SendBroadcast::dispatch($broadcast->id)->afterCommit();

        return response()->json(['broadcast' => ['id' => $broadcast->id, 'recipients' => $recipients, 'status' => $broadcast->status]], 201);
    }

    /** @return array{crop: ?string, union: ?string, risk: ?string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'crop' => ['nullable', Rule::in(array_keys(config('agri.crops')))],
            'union' => 'nullable|string|max:80',
            'risk' => 'nullable|in:health,weather',
        ]);

        return ['crop' => $data['crop'] ?? null, 'union' => $data['union'] ?? null, 'risk' => $data['risk'] ?? null];
    }

    private function sentToday(int $officerId): int
    {
        return Broadcast::where('officer_id', $officerId)->where('created_at', '>=', today())->count();
    }
}
