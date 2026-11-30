<?php

namespace App\Services\Passport;

use App\Models\Consent;
use App\Models\PassportShare;
use App\Models\PassportView;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates, revokes, opens and verifies consented passport share links. */
class PassportShares
{
    public function __construct(private PassportBuilder $builder, private PassportSigner $signer, private Audit $audit) {}

    /** @return array{0: PassportShare, 1: string} the share and its one plain token */
    public function create(User $farmer, string $purpose, string $scope, int $days, Request $request): array
    {
        return DB::transaction(function () use ($farmer, $purpose, $scope, $days, $request) {
            $consent = Consent::create([
                'user_id' => $farmer->id,
                'purpose' => config('passport.consent_prefix').$purpose,
                'version' => config('agri.consent.version'),
                'granted_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);

            $expires = now()->addDays($days);
            $snapshot = $this->builder->build($farmer, $scope, [
                'purpose' => $purpose,
                'expires_at' => $expires->toIso8601String(),
                'consent_ref' => $consent->id,
            ]);
            $canonical = $this->signer->canonical($snapshot);
            $hash = hash('sha256', $canonical);
            $token = Str::random((int) config('passport.share.token_length', 48));

            $share = PassportShare::create([
                'user_id' => $farmer->id,
                'consent_id' => $consent->id,
                'token_hash' => PassportShare::hashToken($token),
                'token_encrypted' => $token,
                'purpose' => $purpose,
                'scope' => $scope,
                'snapshot' => $canonical,
                'snapshot_hash' => $hash,
                'signature' => $this->signer->sign($hash),
                'score' => $snapshot['score']['total'],
                'expires_at' => $expires,
            ]);

            $this->audit->record('passport.share_created', $share, ['after' => [
                'purpose' => $purpose, 'scope' => $scope, 'expires_at' => $expires->toIso8601String(),
                'snapshot_hash' => $hash, 'score' => $share->score, 'consent_id' => $consent->id,
            ]]);

            return [$share, $token];
        });
    }

    public function revoke(PassportShare $share): void
    {
        DB::transaction(function () use ($share) {
            $share->forceFill(['revoked_at' => now()])->save();
            if ($share->consent && ! $share->consent->withdrawn_at) {
                $share->consent->update(['withdrawn_at' => now()]);
            }
            $this->audit->record('passport.share_revoked', $share, ['after' => ['purpose' => $share->purpose, 'snapshot_hash' => $share->snapshot_hash]]);
        });
    }

    public function findByToken(string $token): ?PassportShare
    {
        return PassportShare::query()->with('consent')->where('token_hash', PassportShare::hashToken($token))->first();
    }

    public function logView(PassportShare $share, Request $request, string $via): void
    {
        PassportView::create([
            'passport_share_id' => $share->id,
            'ip_hash' => hash_hmac('sha256', 'passport-viewer|'.$request->ip(), (string) config('app.key')),
            'via' => $via,
            'agent' => self::agentFamily((string) $request->userAgent()),
            'created_at' => now(),
        ]);
        PassportShare::query()->whereKey($share->id)->update(['view_count' => DB::raw('view_count + 1'), 'last_viewed_at' => now()]);
    }

    /** What a viewer or lender receives: the frozen snapshot and how to check it. */
    public function publicPayload(PassportShare $share): array
    {
        return [
            'passport' => json_decode($share->snapshot, true, 512, JSON_THROW_ON_ERROR),
            'verification' => [
                'verified' => true,
                'hash' => $share->snapshot_hash,
                'signature' => $share->signature,
                'algorithm' => PassportSigner::ALGORITHM,
                'signed_at' => $share->created_at->toIso8601String(),
                'issuer' => 'AgriNest',
                'verify_url' => '/api/passport/verify',
            ],
            'share' => [
                'purpose' => $share->purpose,
                'scope' => $share->scope,
                'expires_at' => $share->expires_at->toIso8601String(),
                'state' => $share->state(),
            ],
            'is_credit_decision' => false,
            'disclaimer' => config('passport.disclaimer'),
        ];
    }

    /**
     * Checks a snapshot was not altered: by token (the stored copy) or by a payload a lender holds.
     *
     * @return array{valid: bool, authentic: bool, hash_matches: bool, signature_valid: bool, issued: bool, state: string|null, hash: string}
     */
    public function verify(?string $token, ?array $passport, ?string $hash, ?string $signature, Request $request): array
    {
        if ($token !== null) {
            $share = $this->findByToken($token);
            if (! $share) {
                return ['valid' => false, 'authentic' => false, 'hash_matches' => false, 'signature_valid' => false, 'issued' => false, 'state' => null, 'hash' => null];
            }
            $passport = json_decode($share->snapshot, true);
            $hash = $share->snapshot_hash;
            $signature = $share->signature;
        }

        $check = $this->signer->check($passport ?? [], $hash, $signature);
        $share ??= PassportShare::query()->with('consent')->where('snapshot_hash', $check['hash'])->first();
        $issued = $share !== null && hash_equals($share->signature, $this->signer->sign($check['hash']));
        $authentic = $check['hash_matches'] && $check['signature_valid'] && $issued;
        $state = $share?->state();
        if ($share && $authentic) {
            $this->logView($share, $request, 'verify');
        }

        return [
            'valid' => $authentic && $state === 'active',
            'authentic' => $authentic,
            'hash_matches' => $check['hash_matches'],
            'signature_valid' => $check['signature_valid'],
            'issued' => $issued,
            'state' => $authentic ? $state : null,
            'hash' => $check['hash'],
        ];
    }

    public static function agentFamily(string $ua): string
    {
        $ua = strtolower($ua);

        return match (true) {
            $ua === '' => 'unknown',
            str_contains($ua, 'curl') || str_contains($ua, 'python') || str_contains($ua, 'postman') || str_contains($ua, 'okhttp') || str_contains($ua, 'guzzle') || str_contains($ua, 'symfony') => 'api-client',
            str_contains($ua, 'edg/') => 'edge',
            str_contains($ua, 'firefox') => 'firefox',
            str_contains($ua, 'chrome') || str_contains($ua, 'crios') => str_contains($ua, 'mobile') ? 'chrome-mobile' : 'chrome',
            str_contains($ua, 'safari') => str_contains($ua, 'mobile') ? 'safari-mobile' : 'safari',
            default => 'other',
        };
    }
}
