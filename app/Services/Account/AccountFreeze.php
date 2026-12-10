<?php

namespace App\Services\Account;

use App\Exceptions\AccountFrozenException;
use App\Models\User;

/**
 * The single rule for "what may a customer do while their deletion request is open" — used by the website
 * controllers, the mobile API and the services they share (orders, e-mail change), so no entry point can skip it.
 *
 * Still allowed (read-only account): signing in, viewing orders, tickets, invoices and ticket PDFs, paying an order
 * that already exists, removing a push device, contacting support, checking the request's status.
 * Blocked: new orders, profile changes, e-mail change, setting or resetting the password, registering a push device,
 * changing notification preferences.
 */
final class AccountFreeze
{
    public const PROFILE = 'profile';
    public const EMAIL = 'email';
    public const PASSWORD = 'password';
    public const ORDER = 'order';
    public const DEVICE = 'device';
    public const PREFERENCES = 'preferences';

    public static function isFrozen(?User $user): bool
    {
        return AccountDeletionService::hasOpenRequest($user);
    }

    /** @throws AccountFrozenException */
    public static function ensureAllowed(?User $user, string $action): void
    {
        if (self::isFrozen($user)) {
            throw new AccountFrozenException($action);
        }
    }
}
