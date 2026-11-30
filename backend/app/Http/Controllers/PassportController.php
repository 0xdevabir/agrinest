<?php

namespace App\Http\Controllers;

use App\Models\PassportShare;
use App\Models\PassportView;
use App\Services\Passport\PassportBuilder;
use App\Services\Passport\PassportShares;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Krishi Passport: the farmer's own verifiable farm record, consented share links,
 * the public read-only view, the lender JSON API and tamper verification.
 */
class PassportController extends Controller
{
    public function __construct(private PassportShares $shares) {}

    /** GET /api/passport: the farmer's live passport, their share links and who opened them. */
    public function show(Request $request, PassportBuilder $builder): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer'), 403, __('passport.farmers_only', [], 'bn'));

        $shares = PassportShare::query()->with('consent')->where('user_id', $user->id)->latest('id')->limit(50)->get();
        $views = PassportView::query()->whereIn('passport_share_id', $shares->pluck('id'))->latest('id')->limit(100)->get();
        $byId = $shares->keyBy('id');

        return response()->json([
            'passport' => $builder->build($user, 'summary_map'),
            'shares' => $shares->map(fn (PassportShare $s) => $this->shareOut($s))->values(),
            'views' => $views->map(fn (PassportView $v) => [
                'id' => $v->id,
                'share_id' => $v->passport_share_id,
                'purpose' => $byId->get($v->passport_share_id)?->purpose,
                'via' => $v->via,
                'agent' => $v->agent,
                'viewer' => substr($v->ip_hash, 0, 8),
                'at' => $v->created_at->toIso8601String(),
            ])->values(),
            'options' => config('passport.share'),
            'weights' => config('passport.weights'),
        ]);
    }

    /** POST /api/passport/shares {purpose, days, scope}: consent is recorded and the snapshot sealed. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'purpose' => ['required', Rule::in(config('passport.share.purposes'))],
            'scope' => ['required', Rule::in(config('passport.share.scopes'))],
            'days' => ['required', 'integer', Rule::in(config('passport.share.days'))],
            'farmer_id' => ['sometimes', 'integer'],
            'consent' => ['accepted'],
        ], [
            'consent.accepted' => __('passport.consent_required', [], 'bn'),
            'purpose.in' => __('passport.bad_option', [], 'bn'),
            'scope.in' => __('passport.bad_option', [], 'bn'),
            'days.in' => __('passport.bad_option', [], 'bn'),
        ]);
        // A passport belongs to the farmer: nobody, not even their agent, shares it for them.
        abort_unless($user->isRole('farmer'), 403, __('passport.farmers_only', [], 'bn'));
        abort_if(isset($data['farmer_id']) && (int) $data['farmer_id'] !== $user->id, 403, __('passport.not_yours', [], 'bn'));

        $active = PassportShare::query()->where('user_id', $user->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count();
        abort_if($active >= (int) config('passport.share.max_active'), 422, __('passport.too_many', [], 'bn'));

        [$share, $token] = $this->shares->create($user, $data['purpose'], $data['scope'], (int) $data['days'], $request);

        return response()->json([
            'share' => $this->shareOut($share->load('consent'), $token),
            'message' => __('passport.created', [], 'bn'),
            'message_en' => __('passport.created', [], 'en'),
        ], 201);
    }

    /** POST /api/passport/shares/{share}/revoke */
    public function revoke(Request $request, PassportShare $share): JsonResponse
    {
        abort_unless($share->user_id === $request->user()->id, 403, __('passport.not_yours', [], 'bn'));
        if (! $share->revoked_at) {
            $this->shares->revoke($share->load('consent'));
        }

        return response()->json([
            'share' => $this->shareOut($share->fresh('consent')),
            'message' => __('passport.revoked', [], 'bn'),
            'message_en' => __('passport.revoked', [], 'en'),
        ]);
    }

    /** GET /api/passport/v/{token}: the public read-only page's data. */
    public function publicShow(Request $request, string $token): JsonResponse
    {
        return $this->open($request, $token, 'page');
    }

    /** GET /api/passport/v/{token}.json: the same, for a bank or MFI system to integrate. */
    public function publicJson(Request $request, string $token): JsonResponse
    {
        return $this->open($request, $token, 'api');
    }

    /** POST /api/passport/verify {token} or {passport, hash, signature} */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required_without:passport', 'nullable', 'string', 'max:128'],
            'passport' => ['required_without:token', 'nullable', 'array'],
            'hash' => ['nullable', 'string', 'size:64'],
            'signature' => ['required_with:passport', 'nullable', 'string', 'size:64'],
        ]);
        // Read the raw body: input middleware (trim, empty → null) must not reshape what is hashed.
        $raw = json_decode($request->getContent(), true);
        $passport = isset($data['passport']) && is_array($raw['passport'] ?? null) ? $raw['passport'] : null;
        $result = $this->shares->verify($data['token'] ?? null, $passport, $data['hash'] ?? null, $data['signature'] ?? null, $request);
        $key = $result['valid'] ? 'passport.verify_ok' : ($result['authentic'] ? 'passport.verify_inactive' : 'passport.verify_failed');

        return response()->json($result + [
            'message' => __($key, [], 'bn'),
            'message_en' => __($key, [], 'en'),
            'is_credit_decision' => false,
        ]);
    }

    private function open(Request $request, string $token, string $via): JsonResponse
    {
        $share = $this->shares->findByToken($token);
        if (! $share) {
            return $this->gone(404, 'passport.not_found');
        }
        $state = $share->state();
        if ($state !== 'active') {
            return $this->gone(410, $state === 'expired' ? 'passport.expired' : 'passport.revoked_public', $state);
        }
        $this->shares->logView($share, $request, $via);

        return response()->json($this->shares->publicPayload($share))
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function gone(int $status, string $key, ?string $state = null): JsonResponse
    {
        return response()->json(['message' => __($key, [], 'bn'), 'message_en' => __($key, [], 'en'), 'state' => $state], $status)
            ->header('Cache-Control', 'no-store');
    }

    private function shareOut(PassportShare $s, ?string $token = null): array
    {
        $token ??= $s->token_encrypted;

        return [
            'id' => $s->id,
            'purpose' => $s->purpose,
            'scope' => $s->scope,
            'state' => $s->state(),
            'token' => $s->state() === 'active' ? $token : null,
            'path' => $s->state() === 'active' ? '/passport/v/'.$token : null,
            'api_path' => $s->state() === 'active' ? '/api/passport/v/'.$token.'.json' : null,
            'snapshot_hash' => $s->snapshot_hash,
            'score' => $s->score,
            'consent_id' => $s->consent_id,
            'expires_at' => $s->expires_at->toIso8601String(),
            'revoked_at' => $s->revoked_at?->toIso8601String(),
            'created_at' => $s->created_at->toIso8601String(),
            'view_count' => (int) $s->view_count,
            'last_viewed_at' => $s->last_viewed_at?->toIso8601String(),
        ];
    }
}
