<?php

namespace App\Support;

use Illuminate\Support\Str;

/** S1/S2 helpers: unguessable QR payloads and tagged short download links (see config/tickets.php). */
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

    /** Keyed tag for /t/{number}?k=…; cannot be computed without the app key. */
    public static function shortLinkTag(string $ticketNumber): string
    {
        return substr(hash_hmac('sha256', 'ticket-short-link|'.$ticketNumber, (string) config('app.key')), 0, 20);
    }

    public static function shortLinkTagValid(string $ticketNumber, ?string $tag): bool
    {
        return is_string($tag) && hash_equals(self::shortLinkTag($ticketNumber), $tag);
    }
}
