<?php

namespace App\Services\Mobile;

use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\User;
use App\Support\CustomerPortal;
use Illuminate\Support\Str;

/**
 * Read-only view of a customer's digital ticket for the app. It decides nothing new: status and QR visibility come from
 * the same rules the website portal uses (CustomerPortal::ticketBadge / ::qrVisible and Ticket::isRefundCanceled).
 *
 * The QR payload (today: the ticket number, exactly what the website QR encodes) is only ever returned by
 * qrPayload(), which callers use on the single-ticket endpoint after ownership was checked.
 */
class MobileTicketPresenter
{
    public const STATUS_VALID = 'valid';
    public const STATUS_USED = 'used';
    public const STATUS_CANCELED = 'canceled';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_EVENT_ENDED = 'event_ended';

    public const QR_VISIBLE = 'visible';
    public const QR_UNAVAILABLE = 'unavailable';
    // Reserved in the contract for QR release schedules (not implemented on main today): 'locked', 'scheduled'.

    public function event(IssuedTicket $ticket): ?Event
    {
        $event = $ticket->orderItem?->event;
        if ($event) {
            return $event;
        }

        // Legacy tickets without an event link: same name-based fallback the website uses for PDFs/wallet passes.
        $name = (string) ($ticket->ticket_name ?? '');
        foreach (collect([trim(Str::beforeLast($name, ' - ')), trim(Str::before($name, ' - ')), trim($name)])->filter()->unique() as $candidate) {
            if ($found = Event::query()->where('name', $candidate)->first()) {
                return $found;
            }
        }

        return null;
    }

    public function status(IssuedTicket $ticket, ?Event $event): string
    {
        if ($ticket->dashboardTicket?->isRefundCanceled()) {
            return self::STATUS_REFUNDED;
        }

        return match (CustomerPortal::ticketBadge($ticket, $event)[0]) {
            'Canceled' => self::STATUS_CANCELED,
            'Checked in' => self::STATUS_USED,
            'Event ended' => self::STATUS_EVENT_ENDED,
            default => self::STATUS_VALID,
        };
    }

    /** @return array{state: string, reason: ?string, available_at: ?string} */
    public function qrState(IssuedTicket $ticket, ?Event $event): array
    {
        if (CustomerPortal::qrVisible($ticket, $event) && ! $ticket->dashboardTicket?->isRefundCanceled()) {
            return ['state' => self::QR_VISIBLE, 'reason' => null, 'available_at' => null];
        }

        return ['state' => self::QR_UNAVAILABLE, 'reason' => $this->status($ticket, $event), 'available_at' => null];
    }

    /** The value to encode in the QR, or null when the QR must not be shown. */
    public function qrPayload(IssuedTicket $ticket, ?Event $event): ?string
    {
        return $this->qrState($ticket, $event)['state'] === self::QR_VISIBLE ? (string) $ticket->ticket_number : null;
    }

    /** @return list<string> buyer and/or holder */
    public function relationship(IssuedTicket $ticket, User $user): array
    {
        $roles = [];
        $order = $ticket->order;

        if ($order && ! $order->owner_unverified && ((int) $order->user_id === (int) $user->id
            || ($order->user_id === null && $user->email_verified_at && mb_strtolower((string) $order->customer?->email) === mb_strtolower((string) $user->email)))) {
            $roles[] = 'buyer';
        }

        if ($user->email_verified_at && mb_strtolower(trim((string) $ticket->holder_email)) === mb_strtolower((string) $user->email)) {
            $roles[] = 'holder';
        }

        return $roles;
    }
}
