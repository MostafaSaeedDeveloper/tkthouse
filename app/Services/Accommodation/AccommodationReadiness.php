<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationPeriod;
use App\Models\Event;
use App\Models\EventTicket;

/**
 * What still needs a human before the stay selector can sell an accommodation ticket. Shown inside the event editor only;
 * the same rules decide which accommodation tickets the public page and checkout accept.
 */
final class AccommodationReadiness
{
    public function __construct(private readonly AccommodationInventory $inventory)
    {
    }

    /**
     * @return array{
     *   ready: bool,
     *   blocking: list<string>,
     *   tickets: array<int, array{name: string, ready: bool, issues: list<string>, legacy_units: int, legacy_decided: bool}>,
     *   ready_ticket_ids: list<int>
     * }
     */
    public function check(Event $event): array
    {
        $periods = $event->accommodationPeriods()->get();
        $activePeriods = $periods->filter(fn (AccommodationPeriod $p) => $p->isSellable());
        $blocking = [];

        if ($periods->isEmpty()) {
            $blocking[] = 'Add at least one stay period.';
        }
        foreach ($periods as $p) {
            if ($p->is_active && $p->needs_confirmation) {
                $blocking[] = "Confirm the check-in and check-out times of “{$p->name}”.";
            } elseif ($p->is_active && ! $p->hasValidDates()) {
                $blocking[] = "Set the check-in and check-out of “{$p->name}”.";
            }
        }

        $tickets = [];
        $readyIds = [];
        $accTickets = EventTicket::query()->where('event_id', $event->id)->where('ticket_category', EventTicket::ACCOMMODATION)
            ->with('accommodationRates')->orderBy('sort_order')->orderBy('id')->get();

        foreach ($accTickets as $ticket) {
            $issues = $this->ticketIssues($ticket, $activePeriods);
            $legacy = $this->inventory->legacyUnits($ticket);
            $decided = $legacy === 0 || in_array($ticket->legacy_commitments, [AccommodationInventory::LEGACY_ALL_PERIODS, AccommodationInventory::LEGACY_EXCLUDED], true);
            if (! $decided) {
                $issues[] = "{$legacy} earlier ".($legacy === 1 ? 'sale has' : 'sales have').' no stay recorded: choose how they count against the quantity.';
            }
            $ready = $issues === [] && $ticket->status === 'active';
            if ($ready) {
                $readyIds[] = $ticket->id;
            }
            $tickets[$ticket->id] = ['name' => $ticket->name, 'ready' => $ready, 'issues' => $issues, 'legacy_units' => $legacy, 'legacy_decided' => $decided];
        }

        if ($accTickets->isEmpty()) {
            $blocking[] = 'Mark at least one ticket as Accommodation in the Tickets section.';
        } elseif ($readyIds === []) {
            $blocking[] = 'No accommodation ticket is complete yet.';
        }

        return ['ready' => $blocking === [] && $readyIds !== [], 'blocking' => array_values(array_unique($blocking)), 'tickets' => $tickets, 'ready_ticket_ids' => $readyIds];
    }

    /** Configuration problems of one ticket (does not look at sales). */
    public function ticketIssues(EventTicket $ticket, $activePeriods = null): array
    {
        $activePeriods ??= AccommodationPeriod::query()->where('event_id', $ticket->event_id)->get()->filter->isSellable();
        $issues = [];
        if ($ticket->accommodation_inventory === null) {
            $issues[] = 'Enter the number of available units.';
        }
        if (! $ticket->minimum_guests || ! $ticket->maximum_guests || $ticket->maximum_guests < $ticket->minimum_guests) {
            $issues[] = 'Enter the guest capacity (minimum and maximum).';
        }
        $sellable = $ticket->accommodationRates->filter(fn ($r) => $r->isSellable() && $activePeriods->contains('id', $r->accommodation_period_id));
        if ($sellable->isEmpty()) {
            $issues[] = 'Enable at least one stay and enter its price.';
        }

        return $issues;
    }

    /** Ticket ids the stay selector may sell right now. */
    public function sellableTicketIds(Event $event): array
    {
        return $event->usesAccommodationSelector() ? $this->check($event)['ready_ticket_ids'] : [];
    }
}
