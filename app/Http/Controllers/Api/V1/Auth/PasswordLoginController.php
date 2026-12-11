<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * E-mail/username + password sign-in for customers, with the same credential rule as the website login
 * (CustomerAuthController::login): e-mail or username, password, active account. No web session is created.
 */
class PasswordLoginController extends Controller
{
    use AuthResponses;

    private const MAX_ATTEMPTS = 5;

    public function store(LoginRequest $request, MobileTokenIssuer $tokens): JsonResponse
    {
        $login = trim((string) $request->validated('login'));
        $throttleKey = 'api-login:'.sha1(mb_strtolower($login)).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            return $this->error('too_many_attempts', 'Too many sign-in attempts. Please try again later.', 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($throttleKey));
        }

        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $provider = Auth::createUserProvider('users');
        $user = $provider->retrieveByCredentials([$field => $login]);

        if (! $user || $user->is_active === false || ! $provider->validateCredentials($user, ['password' => (string) $request->validated('password')])) {
            RateLimiter::hit($throttleKey, 60);

            return $this->error('invalid_credentials', 'Invalid credentials.', 422, ['errors' => ['login' => ['Invalid credentials.']]]);
        }

        RateLimiter::clear($throttleKey);

        if (! $tokens->canIssueFor($user)) {
            return $this->error('account_not_permitted', 'Staff accounts cannot sign in to the customer app.', 403);
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();

        return $this->tokenResponse($tokens->issue($user, $request->validated('device_name')));
    }
}
