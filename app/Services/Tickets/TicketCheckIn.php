<?php

namespace App\Services\Tickets;

use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\User;
use App\Support\TicketLinks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place that decides whether a scanned ticket is admitted. The website scanner (Admin\TicketController) uses it,
 * and any other scanner client must use it too, so there is a single check-in engine.
 *
 * Admission rules (all enforced on a row lock, so two scanners cannot both admit the same ticket):
 *  - a refunded ticket is never admitted;
 *  - a ticket canceled by staff is never admitted, and the scanner cannot reactivate it (that is an admin edit);
 *  - a ticket already checked in is not admitted twice;
 *  - a ticket of another event than the one being scanned for is refused;
 *  - otherwise the ticket is checked in and the scan is logged.
 * Nothing else changes: ticket statuses keep their meaning, and no rule about event dates is added.
 */
class TicketCheckIn
{
    public const ADMITTED = 'admitted';
    public const ALREADY_CHECKED_IN = 'already_checked_in';
    public const CANCELED = 'canceled';
    public const REFUNDED = 'refunded';
    public const WRONG_EVENT = 'wrong_event';
    public const NOT_FOUND = 'not_found';
    public const UPDATED = 'updated';

    /** Statuses the scanner endpoint accepts (unchanged from before). */
    public const STATUSES = ['not_checked_in', 'checked_in', 'canceled'];

    /** The ticket number inside a scanned value: the first run of 8+ digits, else the value itself (unchanged rule). */
    public static function extractTicketNumber(string $payload): string
    {
        if (preg_match('/\d{8,}/', $payload, $matches) === 1) {
            return $matches[0];
        }

        return $payload;
    }

    /**
     * The ticket a scanned value names, limited to $scopeEvents (empty = no limit). Old tickets are found by number or
     * by their stored payload exactly as before; a secure payload (S1) is matched exactly. With the strict switch on, a
     * ticket that has a secure payload must be presented by it, so a code made from a guessed number is refused.
     *
     * @param  Collection<int, \App\Models\Event>  $scopeEvents
     */
    public function find(string $payload, Collection $scopeEvents): ?Ticket
    {
        $payload = trim($payload);
        if ($payload === '') {
            return null;
        }

        $query = Ticket::query()->with('order');

        if (TicketLinks::isSecurePayload($payload)) {
            $query->where('qr_payload', $payload);
        } else {
            $ticketNumber = self::extractTicketNumber($payload);
            $query->where(function (Builder $q) use ($payload, $ticketNumber) {
                $q->where('ticket_number', $ticketNumber)
                    ->orWhere('qr_payload', $payload)
                    ->orWhere('ticket_number', $payload);
            });
        }

        self::scopeToEvents($query, $scopeEvents);

        $ticket = $query->first();

        if ($ticket && config('tickets.scanner_require_secure_payload')
            && TicketLinks::isSecurePayload($ticket->qr_payload) && ! hash_equals((string) $ticket->qr_payload, $payload)) {
            return null;
        }

        return $ticket;
    }

    /** Whether the ticket belongs to the event (by id; legacy tickets without one by the "Event - Type" name). */
    public static function belongsToEvent(Ticket $ticket, \App\Models\Event $event): bool
    {
        if ($ticket->event_id !== null) {
            return (int) $ticket->event_id === (int) $event->id;
        }

        $name = (string) ($ticket->name ?? '');

        return $name === $event->name || str_starts_with($name, $event->name.' - ');
    }

    /**
     * Applies a status change requested by a scanner, after re-reading the ticket under a row lock.
     *
     * @param  array{payload?: string, ip?: ?string, user_agent?: ?string, event?: ?\App\Models\Event}  $context
     * @return array{result: string, ticket: Ticket, previous_status: ?string}
     */
    public function apply(Ticket $ticket, string $status, ?User $staff, array $context = []): array
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown ticket status.');
        }

        $event = $context['event'] ?? null;
        if ($event && ! self::belongsToEvent($ticket, $event)) {
            $this->log($ticket, 'status_update_rejected_wrong_event', $ticket->status, $ticket->status, $staff, $context);

            return ['result' => self::WRONG_EVENT, 'ticket' => $ticket, 'previous_status' => $ticket->status];
        }

        $previous = null;
        $result = DB::transaction(function () use ($ticket, $status, &$previous) {
            $current = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();
            if (! $current) {
                return self::NOT_FOUND; // deleted meanwhile
            }

            $ticket->setRawAttributes($current->getAttributes(), true);
            $previous = $current->status;

            if ($current->isRefundCanceled()) {
                return self::REFUNDED;
            }
            // Staff-canceled: refused for every scanner status change, so it cannot be reactivated and then admitted here.
            if ($current->status === 'canceled') {
                return self::CANCELED;
            }
            if ($status === 'checked_in' && $current->status === 'checked_in') {
                return self::ALREADY_CHECKED_IN;
            }

            $current->update([
                'status' => $status,
                'checked_in_at' => $status === 'checked_in' ? now() : null,
                'canceled_at' => $status === 'canceled' ? now() : null,
            ]);
            $ticket->setRawAttributes($current->getAttributes(), true);

            return $status === 'checked_in' ? self::ADMITTED : self::UPDATED;
        });

        $action = match ($result) {
            self::ADMITTED, self::UPDATED => 'status_update',
            self::ALREADY_CHECKED_IN => 'status_update_rejected_duplicate',
            self::REFUNDED => 'status_update_rejected_refunded',
            self::CANCELED => 'status_update_rejected_canceled',
            default => null,
        };

        if ($action) {
            $new = in_array($result, [self::ADMITTED, self::UPDATED], true) ? $status : $previous;
            $this->log($ticket, $action, $previous, $new, $staff, $context);
        }

        return ['result' => $result, 'ticket' => $ticket, 'previous_status' => $previous];
    }

    /** Check-in only: the admission call every scanner makes. */
    public function admit(Ticket $ticket, ?User $staff, array $context = []): array
    {
        return $this->apply($ticket, 'checked_in', $staff, $context);
    }

    /** Audit row in scan_logs, with the same columns the scanner has always written. */
    public function log(?Ticket $ticket, string $action, ?string $previous, ?string $new, ?User $staff, array $context = []): ScanLog
    {
        return ScanLog::create([
            'ticket_id' => $ticket?->id,
            'event_id' => $ticket?->event_id,
            'event_name' => $ticket?->eventLabel(),
            'ticket_number' => $ticket?->ticket_number ?? ($context['ticket_number'] ?? null),
            'action' => $action,
            'previous_status' => $previous,
            'new_status' => $new,
            'payload' => $context['payload'] ?? $ticket?->ticket_number,
            'scanned_by_user_id' => $staff?->id,
            'scanner_name' => $staff?->name,
            'ip_address' => $context['ip'] ?? null,
            'user_agent' => (string) ($context['user_agent'] ?? ''),
            'scanned_at' => now(),
        ]);
    }

    /**
     * @param  Collection<int, \App\Models\Event>  $events  empty = no limit
     */
    public static function scopeToEvents(Builder $query, Collection $events): void
    {
        if ($events->isEmpty()) {
            return;
        }

        $query->where(function (Builder $scope) use ($events) {
            $scope->whereIn('event_id', $events->pluck('id')->all())
                ->orWhere(function (Builder $legacy) use ($events) {
                    $legacy->whereNull('event_id')->where(function (Builder $names) use ($events) {
                        foreach ($events->pluck('name') as $name) {
                            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $name);
                            $names->orWhere('name', $name)->orWhereRaw("name LIKE ? ESCAPE '!'", [$escaped.' - %']);
                        }
                    });
                });
        });
    }
}
