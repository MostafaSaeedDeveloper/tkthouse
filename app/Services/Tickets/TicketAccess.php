<?php

namespace App\Services\Tickets;

use App\Models\Ticket;
use App\Models\TicketDownloadGrant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * S2: the only way to download a ticket PDF without signing in.
 *
 * A grant is 256 random bits (base64url, 43 characters), bound to ONE ticket, with an expiry, an optional use limit and
 * a revocation time. Only its SHA-256 is stored. Ticket numbers are never accepted in its place: a number is
 * predictable, a grant is not. Refunded/canceled or deleted tickets never download, whatever the grant says.
 *
 * Signed-in customers keep using their account (ownership check) and the app uses its bearer token; neither needs this.
 */
class TicketAccess
{
    public const TOKEN_PATTERN = '[A-Za-z0-9_-]{43}';

    /** Per-purpose lifetime and use limit. "link" lifetimes default to the event, see expiryFor(). */
    private const PURPOSES = [
        'whatsapp' => ['ttl' => 'event', 'max_uses' => 50],        // link in the customer's WhatsApp message
        'whatsapp_fetch' => ['ttl' => 120, 'max_uses' => 3],         // minutes: UltraMsg fetches the PDF to attach it
        'checkout' => ['ttl' => 1440, 'max_uses' => 20],             // minutes: guest confirmation page
        'recovery' => ['ttl' => 4320, 'max_uses' => 20],             // minutes: link e-mailed to the address on file
    ];

    /** @return array{0: TicketDownloadGrant, 1: string} the stored grant and the plain token (put it in the link, nowhere else) */
    public function issue(Ticket $ticket, string $purpose): array
    {
        $rule = self::PURPOSES[$purpose] ?? throw new \InvalidArgumentException("Unknown grant purpose {$purpose}");
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $grant = TicketDownloadGrant::query()->create([
            'ticket_id' => $ticket->id,
            'token_hash' => self::hash($token),
            'purpose' => $purpose,
            'expires_at' => $rule['ttl'] === 'event' ? $this->expiryFor($ticket) : now()->addMinutes($rule['ttl']),
            'max_uses' => $rule['max_uses'],
        ]);

        return [$grant, $token];
    }

    public function url(Ticket $ticket, string $purpose): string
    {
        [, $token] = $this->issue($ticket, $purpose);

        return route('front.tickets.grant-download', ['token' => $token]);
    }

    /**
     * The ticket a token opens, counting one use, or null (unknown, expired, used up, revoked, ticket canceled/deleted).
     * The use is counted under a row lock, so a grant can never be used more often than its limit.
     */
    public function redeem(string $token): ?Ticket
    {
        if (! preg_match('/^'.self::TOKEN_PATTERN.'$/', $token)) {
            return null;
        }

        return DB::transaction(function () use ($token) {
            $grant = TicketDownloadGrant::query()->where('token_hash', self::hash($token))->lockForUpdate()->first();
            if (! $grant || $grant->revoked_at || $grant->expires_at->isPast() || ($grant->max_uses !== null && $grant->uses >= $grant->max_uses)) {
                return null;
            }

            $ticket = Ticket::query()->find($grant->ticket_id); // soft-deleted tickets are not found
            if (! $ticket || $ticket->isRefundCanceled() || $ticket->status === 'canceled') {
                return null;
            }

            $grant->forceFill(['uses' => $grant->uses + 1, 'last_used_at' => now()])->save();

            return $ticket;
        });
    }

    /** Revokes every open grant of a ticket (support action, refund, re-issue). Returns how many were revoked. */
    public function revokeAll(Ticket $ticket): int
    {
        return TicketDownloadGrant::query()->where('ticket_id', $ticket->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Links sent for an event keep working until two days after it ends; never less than a day or more than 90 days. */
    public function expiryFor(Ticket $ticket): CarbonInterface
    {
        $event = $ticket->event;
        $end = $event ? ($event->end_date ?? $event->event_date) : null;
        $expiry = $end ? \Illuminate\Support\Carbon::parse($end)->endOfDay()->addDays(2) : now()->addDays(30);

        return $expiry->max(now()->addDay())->min(now()->addDays(90));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
