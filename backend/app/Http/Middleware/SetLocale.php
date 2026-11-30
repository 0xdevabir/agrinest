<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bangla first: API messages are Bangla unless the app asks for English with
 * an `X-Locale: en` header (or `?lang=en`). The browser's Accept-Language is
 * ignored because it reflects the phone, not the language chosen in the app.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $wanted = strtolower((string) ($request->header('X-Locale') ?? $request->query('lang', '')));
        app()->setLocale($wanted === 'en' ? 'en' : 'bn');

        return $next($request);
    }
}
