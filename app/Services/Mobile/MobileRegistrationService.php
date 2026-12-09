<?php

namespace App\Services\Mobile;

use App\Mail\RegisterOtpMail;
use App\Models\User;
use App\Services\Auth\EmailOtpService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * App registration, mirroring the website's "register → e-mail code → account" flow (CustomerAuthController) without a
 * browser session: the pending registration is kept in the cache under an unguessable challenge id that only the app holds.
 *
 *  - 6-digit code, hashed, 10 minutes, single use, at most 5 wrong guesses
 *  - at most 5 codes / hour / e-mail and 30 / hour / IP
 *  - the account is created only after the code is confirmed, with the same fields the website sets
 */
class MobileRegistrationService
{
    /** @return array{status: string, challenge_id?: string} status: sent | limited */
    public function start(array $data, ?string $ip): array
    {
        $email = EmailOtpService::normalize($data['email']);

        if (RateLimiter::tooManyAttempts('api-register-email:'.sha1($email), 5) || RateLimiter::tooManyAttempts('api-register-ip:'.($ip ?? 'x'), 30)) {
            return ['status' => 'limited'];
        }
        RateLimiter::hit('api-register-email:'.sha1($email), 3600);
        RateLimiter::hit('api-register-ip:'.($ip ?? 'x'), 3600);

        $challengeId = Str::random(48);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        Cache::put($this->key($challengeId), [
            'name' => trim($data['name']),
            'email' => $email,
            'phone' => trim($data['phone']),
            'password_hash' => Hash::make($data['password']),
            'otp_hash' => Hash::make($code),
            'attempts' => 0,
        ], now()->addMinutes($this->ttl()));

        Mail::to($email)->send(new RegisterOtpMail($code));

        return ['status' => 'sent', 'challenge_id' => $challengeId];
    }

    /**
     * @return array{status: string, user?: User} status: created | invalid | expired | taken
     */
    public function complete(string $challengeId, string $code): array
    {
        $key = $this->key($challengeId);
        $pending = Cache::get($key);

        if (! is_array($pending) || empty($pending['email'])) {
            return ['status' => 'expired'];
        }

        if (($pending['attempts'] ?? 0) >= (int) config('mobile.register_otp_max_attempts', 5)) {
            Cache::forget($key);

            return ['status' => 'expired'];
        }

        if (! preg_match('/^\d{6}$/', $code) || ! Hash::check($code, (string) $pending['otp_hash'])) {
            $pending['attempts'] = ($pending['attempts'] ?? 0) + 1;
            Cache::put($key, $pending, now()->addMinutes($this->ttl()));

            return ['status' => 'invalid'];
        }

        Cache::forget($key); // single use

        if (EmailOtpService::findUser($pending['email'])) {
            return ['status' => 'taken'];
        }

        // Same fields as CustomerAuthController::verifyRegisterOtp (the website flow).
        $user = User::create([
            'name' => $pending['name'],
            'username' => $this->username($pending['email']),
            'email' => $pending['email'],
            'phone' => $pending['phone'],
            'password' => $pending['password_hash'],
        ]);
        $user->forceFill(['email_verified_at' => now()])->save(); // the code was just confirmed from this mailbox

        return ['status' => 'created', 'user' => $user];
    }

    private function key(string $challengeId): string
    {
        return 'api-register:'.hash('sha256', $challengeId);
    }

    private function ttl(): int
    {
        return max(1, (int) config('mobile.register_otp_ttl_minutes', 10));
    }

    /** Same rule as the website: e-mail local part, slugged, with a numeric suffix when taken. */
    private function username(string $email): string
    {
        $base = Str::of((string) strtok($email, '@'))->slug('_')->value() ?: 'customer';
        $username = $base;
        $suffix = 1;

        while (User::query()->where('username', $username)->exists()) {
            $suffix++;
            $username = $base.'_'.$suffix;
        }

        return $username;
    }
}
