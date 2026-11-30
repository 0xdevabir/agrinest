<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sliding expiry: a token lasts `sanctum.token_ttl_days` from its last use, so an
 * active farmer stays signed in while a lost phone's token dies on its own.
 * The row is written at most once a day per token.
 */
class RefreshTokenExpiry
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken && $token->exists) {
            $expires = now()->addDays((int) config('sanctum.token_ttl_days', 30));
            if (! $token->expires_at || $token->expires_at->lt($expires->copy()->subDay())) {
                $token->forceFill(['expires_at' => $expires])->save();
            }
        }

        return $next($request);
    }
}
