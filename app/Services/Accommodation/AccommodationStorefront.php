<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Event;
use App\Models\EventTicket;
use Illuminate\Support\Collection;

/**
 * What the public event page shows in its Accommodation panel. Read-only: prices, offers and availability come from the same
 * rates and inventory the checkout re-validates, so the page can never offer something checkout would sell differently.
 */
class AccommodationStorefront
{
    /** Below this many units a card says "Only N left". */
    public const LIMITED_AT = 3;

    public function __construct(
        private readonly AccommodationReadiness $readiness,
        private readonly AccommodationInventory $inventory,
    ) {
    }

    /**
     * Null when the event does not sell through the stay selector. Otherwise:
     * periods: [{id, name, nights, check_in_at, check_out_at, from, available}], tickets: [{id, name, ...offers: {periodId: {price, left}}}].
     */
    public function forEvent(Event $event, bool $bookingClosed = false): ?array
    {
        if (! $event->usesAccommodationSelector()) {
            return null;
        }

        $readyIds = $this->readiness->sellableTicketIds($event);
        $tickets = EventTicket::query()->where('event_id', $event->id)->whereIn('id', $readyIds)
            ->where('status', '!=', 'hidden')->orderBy('sort_order')->orderBy('id')->get();
        $periods = AccommodationPeriod::query()->where('event_id', $event->id)->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (AccommodationPeriod $p) => $p->isSellable())->values();
        $rates = AccommodationRate::query()->whereIn('event_ticket_id', $tickets->pluck('id'))->get()
            ->keyBy(fn (AccommodationRate $r) => $r->event_ticket_id.'|'.$r->accommodation_period_id);

        $outTickets = [];
        $offered = [];
        foreach ($tickets as $ticket) {
            $commitments = $this->inventory->commitments($ticket);
            $soldOut = $bookingClosed || $ticket->status === 'sold_out';
            $offers = [];
            foreach ($periods as $period) {
                $rate = $rates->get($ticket->id.'|'.$period->id);
                if (! $rate || ! $rate->isSellable()) {
                    continue;
                }
                $left = $soldOut ? 0 : max(0, (int) $this->inventory->available($ticket, $period, $commitments));
                $offers[$period->id] = ['price' => round((float) $rate->price, 2), 'left' => $left];
                $offered[$period->id][] = $offers[$period->id];
            }
            if ($offers === []) {
                continue;
            }
            $outTickets[] = [
                'id' => $ticket->id,
                'name' => (string) $ticket->name,
                'label' => (string) ($ticket->label ?? ''),
                'description' => (string) ($ticket->description ?? ''),
                'guests' => $ticket->guestLabel(),
                'max' => max(1, (int) ($ticket->max_per_order ?? 10)),
                'from' => min(array_column($offers, 'price')),
                'offers' => $offers,
            ];
        }

        $outPeriods = $periods->filter(fn (AccommodationPeriod $p) => isset($offered[$p->id]))->map(function (AccommodationPeriod $p) use ($offered) {
            $offers = collect($offered[$p->id]);

            return [
                'id' => $p->id,
                'name' => (string) $p->name,
                'nights' => $p->nights(),
                'check_in_at' => $p->check_in_at->toIso8601String(),
                'check_out_at' => $p->check_out_at->toIso8601String(),
                'from' => $offers->min('price'),
                'available' => $offers->sum('left') > 0,
            ];
        })->values()->all();

        if ($outTickets === [] || $outPeriods === []) {
            return ['periods' => [], 'tickets' => [], 'ticket_ids' => $tickets->pluck('id')->all()];
        }

        return ['periods' => $outPeriods, 'tickets' => $outTickets, 'ticket_ids' => $tickets->pluck('id')->all()];
    }

    /** Ids of every accommodation ticket of the event (never listed with the regular tickets while the selector is on). */
    public static function accommodationTicketIds(Collection $tickets): array
    {
        return $tickets->filter(fn (EventTicket $t) => $t->isAccommodation())->pluck('id')->all();
    }
}
