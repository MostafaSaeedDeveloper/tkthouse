<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Services\Checkout\CheckoutIdentity;
use Illuminate\Support\Str;

/**
 * Issues mobile API tokens for CUSTOMER accounts only. Tokens are Sanctum personal access tokens: the plain value is
 * returned once to the app and only its SHA-256 hash is stored. Each device gets its own token, so a single device can
 * be signed out without touching the others. Web sessions are never created or touched here.
 */
class MobileTokenIssuer
{
    public const ABILITY = 'customer';

    public const NAME_PREFIX = 'mobile:';

    public function __construct(private readonly CheckoutIdentity $identity)
    {
    }

    /** Whether this account may sign in to the customer app at all. */
    public function canIssueFor(User $user): bool
    {
        return $user->is_active !== false && ! $this->identity->isStaff($user);
    }

    /** @return array{token: string, token_type: string, expires_at: ?string, user: User} */
    public function issue(User $user, ?string $deviceName): array
    {
        if (! $this->canIssueFor($user)) {
            throw new \LogicException('Mobile tokens are for active customer accounts only.');
        }

        $expiresAt = now()->addDays(max(1, (int) config('mobile.token_ttl_days', 90)));
        $device = Str::limit(trim(strip_tags((string) $deviceName)) ?: 'Mobile device', 80, '');

        $token = $user->createToken(self::NAME_PREFIX.$device, [self::ABILITY], $expiresAt);

        return [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $user,
        ];
    }
}
