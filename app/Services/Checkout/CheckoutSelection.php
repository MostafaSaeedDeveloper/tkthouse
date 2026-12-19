<?php

namespace App\Services\Checkout;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Event;
use App\Models\EventTicket;
use App\Services\Accommodation\AccommodationInventory;
use App\Services\Accommodation\AccommodationReadiness;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Turns a ticket cart into a checkout selection and is the single place that enforces what may be
 * booked: bookable event, active tickets of that event, couple tickets in pairs, per-ticket maximums.
 * A selection is a list of per-person "units" (one per ticket), never a client-supplied price.
 */
class CheckoutSelection
{
    /** Same rule the event page applies: an active event (it stays bookable until an admin changes its status, whatever the date). */
    public function isEventBookable(Event $event): bool
    {
        return $event->status === 'active';
    }

    public function maxAllowedQuantity(EventTicket $ticket): int
    {
        return ((bool) ($ticket->is_couple ?? false) && ! $ticket->isAccommodation()) ? 2 : max(1, (int) ($ticket->max_per_order ?? \App\Support\SystemSettings::get('default_max_tickets_per_order', 10)));
    }

    /** @return array{event_id: int, event_name: string, requires_approval: bool, units: array<int, array<string, mixed>>} */
    public function fromEncodedCart(Event $event, string $encodedCart): array
    {
        $decoded = base64_decode(strtr($encodedCart, '-_', '+/'), true);
        if ($decoded === false) {
            throw ValidationException::withMessages(['cart' => 'Invalid cart data.']);
        }

        $payload = json_decode($decoded, true);
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['cart' => 'Invalid cart format.']);
        }

        // Merge repeated ticket rows so per-order limits cannot be bypassed by splitting a ticket across rows.
        $requested = collect($payload)
            ->filter(fn ($row) => is_array($row))
            ->map(fn ($row) => ['ticket_id' => (int) ($row['ticket_id'] ?? 0), 'qty' => max(1, (int) ($row['qty'] ?? 1)), 'period_id' => max(0, (int) ($row['period_id'] ?? 0)) ?: null])
            ->filter(fn ($row) => $row['ticket_id'] > 0)
            ->groupBy(fn ($row) => $row['ticket_id'].'|'.($row['period_id'] ?? 0))
            ->map(fn ($rows) => ['ticket_id' => (int) $rows->first()['ticket_id'], 'qty' => (int) $rows->sum('qty'), 'period_id' => $rows->first()['period_id']])
            ->values();

        return $this->build($event, $requested);
    }

    /** @param Collection<int, array{ticket_id: int, qty: int, period_id?: int|null}> $requested */
    public function build(Event $event, Collection $requested, bool $lockTickets = false): array
    {
        if (! $this->isEventBookable($event)) {
            throw ValidationException::withMessages(['cart' => 'Booking is closed for this event.']);
        }

        if ($requested->isEmpty()) {
            throw ValidationException::withMessages(['cart' => 'No tickets selected.']);
        }

        $tickets = EventTicket::query()
            ->where('event_id', $event->id)
            ->where('status', 'active')
            ->whereIn('id', $requested->pluck('ticket_id'))
            ->orderBy('id')
            ->when($lockTickets, fn ($q) => $q->lockForUpdate()) // placing an order serialises against an event edit that could remove/hide the ticket
            ->get()
            ->keyBy('id');

        // Accommodation through the stay selector: only complete tickets, active stays, enabled rates. Prices come from the rate.
        $selector = $event->usesAccommodationSelector();
        $sellable = $selector ? app(AccommodationReadiness::class)->sellableTicketIds($event) : [];
        $periods = $selector ? AccommodationPeriod::query()->where('event_id', $event->id)->get()->keyBy('id') : collect();
        $rates = $selector ? AccommodationRate::query()->whereIn('event_ticket_id', $tickets->keys())->get()->keyBy(fn ($r) => $r->event_ticket_id.'|'.$r->accommodation_period_id) : collect();

        $units = [];
        $perTicket = [];
        $stayRequests = [];
        foreach ($requested as $row) {
            $ticket = $tickets->get($row['ticket_id']);
            if (! $ticket) {
                throw ValidationException::withMessages(['cart' => 'One of the selected tickets is no longer available.']);
            }
            $periodId = (int) ($row['period_id'] ?? 0);
            $stay = $selector && $ticket->isAccommodation();

            if ($stay) {
                $period = $periods->get($periodId);
                $rate = $rates->get($ticket->id.'|'.$periodId);
                if (! in_array($ticket->id, $sellable, true)) {
                    throw ValidationException::withMessages(['cart' => "{$ticket->name} is not available for booking right now."]);
                }
                if (! $period || ! $period->isSellable()) {
                    throw ValidationException::withMessages(['cart' => "Please choose an available stay for {$ticket->name}."]);
                }
                if (! $rate || ! $rate->isSellable()) {
                    throw ValidationException::withMessages(['cart' => "{$ticket->name} is not offered for {$period->name}."]);
                }
            } elseif ($periodId > 0) {
                // A stay on a regular ticket (or while the stay selector is off) is never accepted, whatever the browser sent.
                throw ValidationException::withMessages(['cart' => 'One of the selected tickets is no longer available.']);
            }

            if (! $stay && ! $ticket->isAccommodation() && (bool) ($ticket->is_couple ?? false) && (int) $row['qty'] !== 2) {
                throw ValidationException::withMessages(['cart' => "{$ticket->name} is couples only and must be booked as 2 tickets."]);
            }

            // The per-order maximum applies to the ticket as a whole (all stays together); it is a purchase limit, never the inventory.
            $perTicket[$ticket->id] = ($perTicket[$ticket->id] ?? 0) + (int) $row['qty'];
            $max = $this->maxAllowedQuantity($ticket);
            if ($perTicket[$ticket->id] > $max) {
                throw ValidationException::withMessages(['cart' => "Maximum allowed quantity for {$ticket->name} is {$max}."]);
            }

            $base = [
                'ticket_id' => $ticket->id,
                'ticket_name' => $ticket->name,
                'ticket_price' => $ticket->currentPrice(), // the discounted price while an offer runs; never a client-supplied value
                'is_couple' => ! $ticket->isAccommodation() && (bool) $ticket->is_couple,
                'gender' => $ticket->isAccommodation() ? null : $ticket->gender,
                'event_name' => $event->name,
                'category' => $ticket->isAccommodation() ? EventTicket::ACCOMMODATION : EventTicket::ADMISSION,
            ];

            if ($stay) {
                $stayRequests[] = ['ticket' => $ticket, 'period' => $period, 'qty' => (int) $row['qty']];
                $base = array_merge($base, [
                    'ticket_price' => round((float) $rate->price, 2), // the price of the whole stay for one unit, as configured
                    'period_id' => $period->id,
                    'period_name' => $period->name,
                    'check_in_at' => $period->check_in_at->toIso8601String(),
                    'check_out_at' => $period->check_out_at->toIso8601String(),
                    'nights' => $period->nights(),
                    'minimum_guests' => $ticket->minimum_guests,
                    'maximum_guests' => $ticket->maximum_guests,
                ]);
            }

            for ($i = 0; $i < $row['qty']; $i++) {
                $units[] = $base;
            }
        }

        // The complete requested quantity must be available (never a partial booking). Inside the order transaction the ticket rows
        // are locked above, so this check and the insert that follows are atomic against concurrent checkouts.
        if ($stayRequests) {
            app(AccommodationInventory::class)->assertAvailable($stayRequests);
        }

        return [
            'event_id' => $event->id,
            'event_name' => $event->name,
            'requires_approval' => (bool) $event->requires_booking_approval,
            'units' => $units,
        ];
    }

    /**
     * Re-validates a stored selection against current data and returns it rebuilt with CURRENT prices.
     *
     * @param Collection<int, array<string, mixed>> $units
     */
    public function revalidate(Event $event, Collection $units, bool $lockTickets = false): array
    {
        $requested = $units
            ->groupBy(fn ($unit) => (int) ($unit['ticket_id'] ?? 0).'|'.(int) ($unit['period_id'] ?? 0))
            ->map(fn ($rows) => ['ticket_id' => (int) ($rows->first()['ticket_id'] ?? 0), 'qty' => $rows->count(), 'period_id' => ((int) ($rows->first()['period_id'] ?? 0)) ?: null])
            ->filter(fn ($row) => $row['ticket_id'] > 0)
            ->values();

        return $this->build($event, $requested, $lockTickets);
    }
}
