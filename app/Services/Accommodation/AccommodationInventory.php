<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationPeriod;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shared, interval-based inventory for accommodation tickets.
 *
 * An accommodation ticket has ONE pool of units (accommodation_inventory). Every stay of that ticket draws from the same pool.
 * A stay is the half-open interval [check-in, check-out), so a departure and the next arrival may share a boundary.
 *
 *   occupied(t)        = units of all live commitments whose stay contains instant t
 *   available(stay)    = inventory − max occupied(t) over t in [stay.check_in, stay.check_out)
 *
 * Because every commitment is an interval on one time line, "max overlap ≤ inventory" is exactly the condition under which the bookings
 * can be placed on physical units without anyone moving (interval graphs are perfect), so a full stay booked here is always fulfillable
 * on one unit for its entire duration. No per-unit allocation records are needed and none are shown to administrators.
 *
 * A commitment is an order item of the ticket that still holds a unit:
 *   - its order is paid / partially refunded / awaiting approval / on hold, or pending payment within its payment deadline
 *     (an expired hold stops counting the moment its deadline passes, even before the expiry job cancels it);
 *   - its issued ticket (if any) has not been canceled (a refund or cancellation of that unit releases it).
 * Soft-deleted orders do not hold units.
 *
 * Sales recorded without a stay (made before stays existed) are "legacy" commitments. Their stay can't be proven, so unless the
 * administrator explicitly decided they are already accounted for, they conservatively occupy every stay of the event.
 */
final class AccommodationInventory
{
    public const HOLDING_STATUSES = ['paid', 'partially_refunded', 'pending_payment', 'pending_approval', 'on_hold'];

    public const LEGACY_ALL_PERIODS = 'all_periods';
    public const LEGACY_EXCLUDED = 'excluded';

    /**
     * Live commitments of a ticket as intervals.
     *
     * @return list<array{in: Carbon, out: Carbon, qty: int}>
     */
    public function commitments(EventTicket $ticket, ?int $excludeOrderId = null): array
    {
        $out = [];
        foreach ($this->liveItems($ticket, $excludeOrderId) as $item) {
            if ($item->accommodation_check_in_at && $item->accommodation_check_out_at) {
                $out[] = ['in' => $item->accommodation_check_in_at, 'out' => $item->accommodation_check_out_at, 'qty' => max(1, (int) $item->quantity)];
            }
        }

        $legacy = $this->legacyUnits($ticket, $excludeOrderId);
        if ($legacy > 0 && $ticket->legacy_commitments !== self::LEGACY_EXCLUDED && ($span = $this->eventSpan($ticket))) {
            $out[] = ['in' => $span[0], 'out' => $span[1], 'qty' => $legacy];
        }

        return $out;
    }

    /** Units still free for a stay, or null when the ticket has no inventory configured (not sellable). */
    public function available(EventTicket $ticket, AccommodationPeriod $period, ?array $commitments = null, ?int $excludeOrderId = null): ?int
    {
        if ($ticket->accommodation_inventory === null || ! $period->hasValidDates()) {
            return null;
        }
        $commitments ??= $this->commitments($ticket, $excludeOrderId);

        return max(0, (int) $ticket->accommodation_inventory - self::maxOverlap($commitments, $period->check_in_at, $period->check_out_at));
    }

    /**
     * Availability of every accommodation ticket of an event, per stay.
     *
     * @return array<int, array<int, int|null>> [ticket_id][period_id] => units left (null = not configured)
     */
    public function matrix(Event $event): array
    {
        $periods = $event->accommodationPeriods()->get();
        $out = [];
        foreach (EventTicket::query()->where('event_id', $event->id)->where('ticket_category', EventTicket::ACCOMMODATION)->get() as $ticket) {
            $commitments = $this->commitments($ticket);
            foreach ($periods as $period) {
                $out[$ticket->id][$period->id] = $this->available($ticket, $period, $commitments);
            }
        }

        return $out;
    }

    /**
     * Refuses a request that cannot be fulfilled COMPLETELY. Requests of the same ticket are checked together (two stays of one order
     * compete for the same units). Call inside the order transaction after locking the ticket rows.
     *
     * @param  iterable<array{ticket: EventTicket, period: AccommodationPeriod, qty: int}>  $requests
     * @throws ValidationException
     */
    public function assertAvailable(iterable $requests, ?int $excludeOrderId = null): void
    {
        if ($problem = $this->firstShortage($requests, $excludeOrderId)) {
            throw ValidationException::withMessages(['cart' => $problem]);
        }
    }

    /** Same check, returning a customer-readable reason or null. */
    public function firstShortage(iterable $requests, ?int $excludeOrderId = null): ?string
    {
        $byTicket = [];
        foreach ($requests as $r) {
            $byTicket[$r['ticket']->id][] = $r;
        }

        foreach ($byTicket as $rows) {
            $ticket = $rows[0]['ticket'];
            $commitments = $this->commitments($ticket, $excludeOrderId);
            foreach ($rows as $r) {
                $left = $this->available($ticket, $r['period'], $commitments);
                if ($left === null || $left < $r['qty']) {
                    $left = (int) $left;

                    return $left === 0
                        ? "{$ticket->name} is fully booked for {$r['period']->name}."
                        : "Only {$left} {$ticket->name} ".($left === 1 ? 'is' : 'are')." left for {$r['period']->name}.";
                }
                $commitments[] = ['in' => $r['period']->check_in_at, 'out' => $r['period']->check_out_at, 'qty' => $r['qty']];
            }
        }

        return null;
    }

    /**
     * Can this (already created) order's accommodation still be honoured in full? Used when a payment arrives for an order that may
     * have lost its hold (late payment). Locks the ticket rows; returns a review reason or null.
     */
    public function orderShortage(Order $order): ?string
    {
        $items = $order->items()->whereNotNull('accommodation_period_id')->where('ticket_category', EventTicket::ACCOMMODATION)->get();
        if ($items->isEmpty()) {
            return null;
        }

        $tickets = EventTicket::query()->whereIn('id', $items->pluck('event_ticket_id')->filter()->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $requests = [];
        foreach ($items->groupBy(fn ($i) => $i->event_ticket_id.'|'.$i->accommodation_check_in_at?->timestamp.'|'.$i->accommodation_check_out_at?->timestamp) as $group) {
            $first = $group->first();
            $ticket = $tickets->get($first->event_ticket_id);
            if (! $ticket || ! $first->accommodation_check_in_at || ! $first->accommodation_check_out_at) {
                return 'accommodation_unavailable';
            }
            // The stay exactly as sold (snapshot dates), even if the stay was edited later.
            $period = new AccommodationPeriod([
                'name' => (string) data_get($first->accommodation_snapshot, 'period_name', 'the selected stay'),
                'check_in_at' => $first->accommodation_check_in_at,
                'check_out_at' => $first->accommodation_check_out_at,
            ]);
            $requests[] = ['ticket' => $ticket, 'period' => $period, 'qty' => (int) $group->sum(fn ($i) => max(1, (int) $i->quantity))];
        }

        return $this->firstShortage($requests, $order->id) ? 'accommodation_unavailable' : null;
    }

    /** Sales recorded without a stay that still hold a unit (linked by id, plus older text-only sales of this exact ticket name). */
    public function legacyUnits(EventTicket $ticket, ?int $excludeOrderId = null): int
    {
        $units = 0;
        foreach ($this->liveItems($ticket, $excludeOrderId, legacy: true) as $item) {
            $units += max(1, (int) $item->quantity);
        }

        return $units;
    }

    /**
     * Max units in use at any instant of [from, to). Only check-in instants can raise the count, so the start of the window and every
     * commitment start inside it are the only points to test.
     *
     * @param  list<array{in: Carbon, out: Carbon, qty: int}>  $commitments
     */
    public static function maxOverlap(array $commitments, Carbon $from, Carbon $to): int
    {
        $points = [$from->getTimestamp()];
        foreach ($commitments as $c) {
            $t = $c['in']->getTimestamp();
            if ($t > $from->getTimestamp() && $t < $to->getTimestamp()) {
                $points[] = $t;
            }
        }

        $max = 0;
        foreach ($points as $t) {
            $used = 0;
            foreach ($commitments as $c) {
                if ($c['in']->getTimestamp() <= $t && $t < $c['out']->getTimestamp()) {
                    $used += $c['qty'];
                }
            }
            $max = max($max, $used);
        }

        return $max;
    }

    /** @return Collection<int, OrderItem> */
    private function liveItems(EventTicket $ticket, ?int $excludeOrderId, bool $legacy = false): Collection
    {
        $prefix = optional($ticket->event)->name;
        $query = OrderItem::query()
            ->with('order')
            ->whereHas('order', fn ($o) => $o->whereIn('status', self::HOLDING_STATUSES))
            ->when($excludeOrderId, fn ($q) => $q->where('order_id', '!=', $excludeOrderId))
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('tickets')->whereColumn('tickets.order_item_id', 'order_items.id')
                    ->where('tickets.status', 'canceled')->whereNull('tickets.deleted_at');
            });

        if ($legacy) {
            $query->whereNull('accommodation_check_in_at')->where(function ($q) use ($ticket, $prefix) {
                $q->where('event_ticket_id', $ticket->id)
                    ->orWhere(fn ($w) => $w->whereNull('event_ticket_id')->where('event_id', $ticket->event_id)
                        ->whereIn('ticket_name', array_values(array_unique(array_filter([$prefix ? $prefix.' - '.$ticket->name : null, $ticket->name])))));
            });
        } else {
            $query->where('event_ticket_id', $ticket->id)->whereNotNull('accommodation_check_in_at');
        }

        return $query->get()->filter(function (OrderItem $item) {
            $order = $item->order;
            if (! $order) {
                return false;
            }
            if ($order->status === 'pending_payment') {
                $deadline = $order->paymentDeadlineAt();

                return $deadline === null || now()->lt($deadline);
            }

            return true;
        })->values();
    }

    /** @return array{0: Carbon, 1: Carbon}|null earliest check-in to latest check-out over the event's stays */
    private function eventSpan(EventTicket $ticket): ?array
    {
        $periods = AccommodationPeriod::query()->where('event_id', $ticket->event_id)->get()->filter->hasValidDates();
        if ($periods->isEmpty()) {
            return null;
        }

        return [$periods->min('check_in_at'), $periods->max('check_out_at')];
    }
}
