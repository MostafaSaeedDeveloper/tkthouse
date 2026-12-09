<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For endpoints a guest may call but a signed-in customer gets extra context from (quote, buyer check): without a bearer
 * token the request continues as a guest; with one, the token must be a valid customer token (same checks as
 * EnsureApiCustomer) — an expired or revoked token answers 401 so the app can sign in again instead of silently
 * continuing as a guest.
 */
class OptionalApiCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            return $next($request);
        }

        if (! Auth::guard('sanctum')->user()) {
            return response()->json(['message' => 'Unauthenticated.', 'code' => 'unauthenticated'], 401)->header('Cache-Control', 'no-store');
        }

        Auth::shouldUse('sanctum');

        return app(EnsureApiCustomer::class)->handle($request, $next);
    }
}
