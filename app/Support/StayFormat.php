<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Display helpers for stay snapshots. Local times are shown as stored ("Y-m-d H:i" in the listing timezone), always with the year. */
final class StayFormat
{
    public static function local(?string $value, string $format = 'D j M Y, g:i A'): string
    {
        if (! $value) {
            return 'To be confirmed';
        }

        return CarbonImmutable::createFromFormat('Y-m-d H:i', $value)->format($format);
    }

    public static function money(float|string|null $amount, string $currency = 'EGP'): string
    {
        return number_format((float) $amount, 2).' '.$currency;
    }
}
