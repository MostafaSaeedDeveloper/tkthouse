<?php

namespace App\Support;

use Illuminate\Support\Str;

/** S1 helpers: unguessable QR payloads (see config/tickets.php). */
class TicketLinks
{
    public const SECURE_PREFIX = 'TKH-';

    /** Letters only, so the scanner's "8+ digits = ticket number" parsing can never misread it (~122 bits). */
    public static function newSecurePayload(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $out = '';
        for ($i = 0; $i < 26; $i++) {
            $out .= $alphabet[random_int(0, 25)];
        }

        return self::SECURE_PREFIX.$out;
    }

    public static function isSecurePayload(?string $payload): bool
    {
        return is_string($payload) && Str::startsWith($payload, self::SECURE_PREFIX) && strlen($payload) === strlen(self::SECURE_PREFIX) + 26;
    }

    /** A secure payload no other ticket (including soft-deleted ones) already carries. */
    public static function newUniqueSecurePayload(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $payload = self::newSecurePayload();
            if (! \App\Models\Ticket::withTrashed()->where('qr_payload', $payload)->exists()) {
                return $payload;
            }
        }

        throw new \RuntimeException('Could not generate a unique ticket QR payload.'); // ~2^-122 per attempt: never expected
    }
}
