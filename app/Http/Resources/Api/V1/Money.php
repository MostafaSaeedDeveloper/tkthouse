<?php

namespace App\Http\Resources\Api\V1;

/** Money is always sent as a decimal string plus currency, computed on the server. The app only displays it. */
final class Money
{
    public const CURRENCY = 'EGP';

    /** @return array{amount: string, currency: string}|null */
    public static function of(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ['amount' => number_format(round((float) $value, 2), 2, '.', ''), 'currency' => self::CURRENCY];
    }
}
