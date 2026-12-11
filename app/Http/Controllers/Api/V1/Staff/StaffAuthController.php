<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiStaffScanner;
use App\Services\Mobile\StaffScannerAccess;
use App\Services\Tickets\TicketCheckIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Staff scanner sign-in for the app. Same credentials as the website scanner (/scanner): username or e-mail, password,
 * active account; then the account must have "scanner.access". The token carries only the "staff-scanner" ability and
 * expires after a shift (config mobile.staff_scanner.token_ttl_hours).
 */
class StaffAuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function login(Request $request, StaffScannerAccess $access, TicketCheckIn $checkIn): JsonResponse
    {
        if (! config('mobile.staff_scanner.enabled')) {
            return EnsureApiStaffScanner::deny('staff_scanner_disabled', 'The staff scanner is not available in the app yet. Use the website scanner.', 503);
        }

        $data = $request->validate([
            'login' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $login = trim($data['login']);
        $throttleKey = 'api-staff-login:'.sha1(mb_strtolower($login)).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            return response()->json(['message' => 'Too many sign-in attempts. Please try again later.', 'code' => 'too_many_attempts'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($throttleKey))->header('Cache-Control', 'no-store');
        }

        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $provider = Auth::createUserProvider('users');
        $user = $provider->retrieveByCredentials([$field => $login]);

        if (! $user || $user->is_active === false || ! $provider->validateCredentials($user, ['password' => $data['password']])) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json(['message' => 'Invalid credentials.', 'code' => 'invalid_credentials', 'errors' => ['login' => ['Invalid credentials.']]], 422)
                ->header('Cache-Control', 'no-store');
        }

        RateLimiter::clear($throttleKey);

        if (! $access->allowed($user)) {
            return EnsureApiStaffScanner::deny('scanner_not_permitted', 'This account may not use the scanner.', 403);
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        $checkIn->log(null, 'scanner_login', null, null, $user, ['ip' => $request->ip(), 'user_agent' => 'app: '.$request->userAgent(), 'payload' => null]);

        return response()->json(['data' => $access->issue($user, $data['device_name'] ?? null) + ['staff' => ['name' => $user->name]]])
            ->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['data' => ['signed_out' => true]])->header('Cache-Control', 'no-store');
    }
}
