<?php

namespace App\Services\Account;

use App\Mail\AccountDeletionCodeMail;
use App\Models\User;
use App\Services\Auth\EmailOtpService;
use App\Services\Checkout\CheckoutIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * E-mail codes for the public account-deletion page. Same limits as the website's sign-in codes (EmailOtpService):
 * 6 digits, 10 minutes, single use, hashed, bound to the browser session, 5 wrong guesses, 30 s between sends,
 * 5 sends / hour / e-mail, 30 / hour / IP. A separate store and e-mail so a deletion code can never sign anyone in,
 * and the e-mail says plainly what it is for. send() never reveals whether an account exists.
 */
class AccountDeletionCodeService
{
    private const TTL_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;
    private const COOLDOWN_SECONDS = 30;

    public function __construct(private readonly CheckoutIdentity $identity)
    {
    }

    /** @return string one of: sent | skipped | cooldown | limited */
    public function send(string $email, string $sessionId, ?string $ip): string
    {
        $email = EmailOtpService::normalize($email);
        $key = $this->key($email);

        if (Cache::has($key.':cooldown')) {
            return 'cooldown';
        }
        if (RateLimiter::tooManyAttempts('deletion-email:'.sha1($email), 5) || RateLimiter::tooManyAttempts('deletion-ip:'.($ip ?? 'x'), 30)) {
            return 'limited';
        }
        RateLimiter::hit('deletion-email:'.sha1($email), 3600);
        RateLimiter::hit('deletion-ip:'.($ip ?? 'x'), 3600);
        Cache::put($key.':cooldown', 1, self::COOLDOWN_SECONDS);

        $user = EmailOtpService::findUser($email);
        if (! $user || $this->identity->isStaff($user)) {
            return 'skipped'; // same answer as "sent"; staff accounts are closed by an administrator, not here
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($key, ['hash' => Hash::make($code), 'session' => $sessionId, 'attempts' => 0], now()->addMinutes(self::TTL_MINUTES));
        Mail::to($user->email)->send(new AccountDeletionCodeMail($code));

        return 'sent';
    }

    /** The verified account, or null (wrong, expired or used code, another browser, too many tries). */
    public function verify(string $email, string $code, string $sessionId): ?User
    {
        $email = EmailOtpService::normalize($email);
        $key = $this->key($email);
        $record = Cache::get($key);

        if (! is_array($record) || ! hash_equals((string) $record['session'], $sessionId)) {
            return null;
        }
        if (($record['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return null;
        }
        if (! preg_match('/^\d{6}$/', $code) || ! Hash::check($code, (string) $record['hash'])) {
            $record['attempts'] = ($record['attempts'] ?? 0) + 1;
            Cache::put($key, $record, now()->addMinutes(self::TTL_MINUTES));

            return null;
        }
        Cache::forget($key);

        $user = EmailOtpService::findUser($email);

        return $user && ! $this->identity->isStaff($user) ? $user : null;
    }

    private function key(string $email): string
    {
        return 'account-deletion-code:'.sha1($email);
    }
}
