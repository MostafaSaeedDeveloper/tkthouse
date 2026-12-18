<?php

namespace App\Services\Mobile\Checkout;

use App\Models\User;
use App\Services\Auth\EmailOtpService;
use App\Services\Checkout\CheckoutIdentity;
use App\Services\Checkout\StaffEmailNotAllowed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Guest checkout in the app follows the website rule "a typed e-mail is never proof": before an order can be placed the
 * buyer proves the mailbox with the e-mail code (EmailOtpService), exactly like the website's checkout verification step.
 *
 *   e-mail of a customer account → a code is sent to it (the buyer signs in to that account by entering it)
 *   new e-mail                   → a passwordless account is created (same fields as CheckoutIdentity) and a code is sent
 *   staff e-mail                 → refused (StaffEmailNotAllowed's message)
 *
 * The answer is the same for "existing" and "new" so the endpoint cannot be used to discover accounts. No password is
 * ever required (deliberate difference from the website, which asks a brand-new guest to choose one): the customer signs
 * in later with an e-mail code, and can set a password from the website if they want one.
 *
 * CheckoutIdentity itself is not used because it is bound to the browser session (it marks "accounts this browser
 * created"); its account-creation lock key is shared so a website and an app checkout for the same new e-mail can never
 * create two accounts.
 */
class MobileBuyerIdentity
{
    public const CHALLENGE_PREFIX = 'api:';

    public function __construct(
        private readonly CheckoutIdentity $identity,
        private readonly EmailOtpService $otp,
    ) {
    }

    /**
     * @param array{first_name: string, last_name: string, email: string, phone: ?string} $buyer
     * @return array{status: string, challenge_id?: string}
     * @throws StaffEmailNotAllowed
     */
    public function startVerification(array $buyer, ?string $ip): array
    {
        $email = EmailOtpService::normalize($buyer['email']);

        $lock = Cache::lock('checkout-account:'.sha1($email), 15);
        $lock->block(8);
        try {
            $existing = EmailOtpService::findUser($email);
            if ($existing && $this->identity->isStaff($existing)) {
                throw new StaffEmailNotAllowed();
            }

            if (! $existing) {
                try {
                    User::create([
                        'name' => trim($buyer['first_name'].' '.$buyer['last_name']),
                        'username' => $this->username($email),
                        'email' => $email,
                        'phone' => $buyer['phone'] ?? null,
                        // Nobody knows this value and it is never sent anywhere: the customer signs in with an e-mail code.
                        'password' => Str::random(64),
                        'passwordless_since' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Created by a concurrent request between the check and the insert: it simply receives the code.
                }
            }
        } finally {
            $lock->release();
        }

        $challengeId = Str::random(48);
        $status = $this->otp->send($email, self::CHALLENGE_PREFIX.$challengeId, $ip);

        return in_array($status, ['limited', 'cooldown'], true) ? ['status' => $status] : ['status' => 'sent', 'challenge_id' => $challengeId];
    }

    /** Same username rule as CheckoutIdentity (which keeps it private). */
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
