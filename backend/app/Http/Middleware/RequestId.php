<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Sentry\State\Scope;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an id, echoes it back as X-Request-Id and adds it to the log
 * context. Context is also carried into queued jobs, so a scan's job logs share the
 * id of the request that created it.
 */
class RequestId
{
    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->headers->get(self::HEADER, '');
        // Accept an upstream id (nginx, the web proxy) only if it is short and plain, so it can't inject into logs.
        $id = preg_match('/^[A-Za-z0-9._-]{8,128}$/', $incoming) ? $incoming : (string) Str::uuid();

        $request->headers->set(self::HEADER, $id);
        Context::add('request_id', $id);

        if (app()->bound('sentry')) {
            \Sentry\configureScope(fn (Scope $scope) => $scope->setTag('request_id', $id));
        }

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
