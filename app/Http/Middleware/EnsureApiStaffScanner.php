<?php

namespace App\Http\Middleware;

use App\Services\Mobile\StaffScannerAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff scanner API guard, applied after auth:sanctum. Every request re-checks, on the server:
 *  - the staff scanner is enabled (MOBILE_STAFF_SCANNER_ENABLED; off by default),
 *  - a personal access token with the "staff-scanner" ability (customer tokens and web sessions are refused),
 *  - the account is still active and still has "scanner.access" (removing the permission ends access at once).
 * Tokens that fail the account checks are deleted.
 */
class EnsureApiStaffScanner
{
    public function __construct(private readonly StaffScannerAccess $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mobile.staff_scanner.enabled')) {
            return self::deny('staff_scanner_disabled', 'The staff scanner is not available in the app yet. Use the website scanner.', 503);
        }

        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user || ! $token instanceof \Laravel\Sanctum\PersonalAccessToken || ! $token->can(StaffScannerAccess::ABILITY)) {
            return self::deny('unauthenticated', 'Unauthenticated.', 401);
        }

        if (! $this->access->allowed($user)) {
            $token->delete();

            return self::deny('scanner_not_permitted', 'This account may not use the scanner.', 403);
        }

        return $next($request);
    }

    public static function deny(string $code, string $message, int $status): Response
    {
        return response()->json(['message' => $message, 'code' => $code], $status)->header('Cache-Control', 'no-store');
    }
}
