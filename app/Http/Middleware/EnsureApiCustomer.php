<?php

namespace App\Http\Middleware;

use App\Services\Checkout\CheckoutIdentity;
use App\Services\Mobile\MobileTokenIssuer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mobile API guard, applied after auth:sanctum. A request passes only when:
 *  - it was authenticated by a personal access token (never a web session) that carries the "customer" ability,
 *  - the account is active, and
 *  - the account is not a staff/admin account (a role granted after the token was issued revokes it here).
 *
 * Tokens that fail the account checks are deleted so they cannot be retried.
 */
class EnsureApiCustomer
{
    public function __construct(private readonly CheckoutIdentity $identity)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        // A session-backed (transient) token or a token without the customer ability is never accepted here.
        if (! $user || ! $token instanceof \Laravel\Sanctum\PersonalAccessToken || ! $token->can(MobileTokenIssuer::ABILITY)) {
            return self::deny('unauthenticated', 'Unauthenticated.', 401);
        }

        if ($user->is_active === false) {
            $token->delete();

            return self::deny('account_disabled', 'This account is disabled. Please contact support.', 403);
        }

        if ($this->identity->isStaff($user)) {
            $token->delete();

            return self::deny('account_not_permitted', 'Staff accounts cannot use the customer app.', 403);
        }

        return $next($request);
    }

    private static function deny(string $code, string $message, int $status): Response
    {
        return response()->json(['message' => $message, 'code' => $code], $status)->header('Cache-Control', 'no-store');
    }
}
