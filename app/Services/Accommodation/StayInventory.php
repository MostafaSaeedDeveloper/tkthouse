<?php

namespace App\Services\Accommodation;

use App\Models\Event;
use App\Models\Order;
use App\Models\StayActivity;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StayReservation;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physical-unit inventory. Night 1, Night 2 and Full stay share the same units; a stay needs ONE unit free for its whole
 * half-open interval [starts_at, ends_at). Two stays overlap when existing_start < requested_end AND existing_end > requested_start.
 *
 * Every write that can take a unit (checkout hold, payment settlement / late re-acquire, admin reassignment, legacy import)
 * locks the candidate UNIT rows in ascending id order and re-checks conflicts under that lock. Locking units (not reservations)
 * also serialises the very first booking. Availability shown to a browser is advisory only.
 */
class StayInventory
{
    /**
     * THE lock order for every accommodation write: the listing row(s) first (exactly what a checkout takes first), then
     * reservation rows, then unit rows. On MySQL/MariaDB a reservation or unit write also needs a shared lock on its listing row,
     * so any other order can deadlock against a checkout. Decisions are then made with LOCKING reads, which always see the latest
     * committed rows even inside an outer transaction whose snapshot is older.
     */
    public function lockListings(iterable $eventIds): void
    {
        $ids = collect($eventIds)->map(fn ($v) => (int) $v)->filter()->unique()->sort()->values();
        if ($ids->isNotEmpty()) {
            Event::query()->whereIn('id', $ids->all())->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** Overlapping blocking reservations (valid holds, confirmed, checked in) for the given units and interval. */
    public function blockingQuery(iterable $unitIds, CarbonInterface $start, CarbonInterface $end, int|array|null $exceptReservationId = null)
    {
        $now = now();
        $except = array_values(array_filter((array) $exceptReservationId));

        return StayReservation::query()
            ->whereIn('stay_unit_id', collect($unitIds)->all())
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->when($except !== [], fn ($q) => $q->whereNotIn('id', $except))
            ->where(function ($q) use ($now) {
                $q->whereIn('status', [StayReservation::CONFIRMED, StayReservation::CHECKED_IN])
                    ->orWhere(fn ($h) => $h->where('status', StayReservation::HELD)
                        ->where(fn ($e) => $e->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', $now)));
            });
    }

    /**
     * Advisory free-unit count per unit type for one period (no locks).
     *
     * @return array<int, int> unit_type_id => free units
     */
    public function availability(Event $event, StayPeriod $period): array
    {
        if (! $period->hasTimes()) {
            return [];
        }
        $units = StayUnit::query()->where('event_id', $event->id)->where('is_active', true)->get(['id', 'stay_unit_type_id']);
        $busy = $this->blockingQuery($units->pluck('id'), $period->starts_at, $period->ends_at)->pluck('stay_unit_id')->unique()->flip();
        $types = StayUnitType::query()->where('event_id', $event->id)->get(['id', 'inventory_target'])->keyBy('id');

        return $units->groupBy('stay_unit_type_id')->map(function ($ofType, $typeId) use ($busy, $types) {
            $busyCount = $ofType->filter(fn ($u) => $busy->has($u->id))->count();
            $free = $ofType->count() - $busyCount;
            $cap = $this->capacity($types->get($typeId), $ofType->count());

            return max(0, min($free, $cap - $busyCount));
        })->filter(fn ($n) => $n > 0)->all();
    }

    /**
     * The sellable capacity of a unit type: its organiser-confirmed stock (inventory_target), never more than its active units.
     * Unit records beyond the confirmed count are never sold, and fewer units than the target never create imaginary supply.
     */
    public function capacity(?StayUnitType $type, int $activeUnits): int
    {
        if (! $type || $type->inventory_target === null) {
            return $activeUnits;
        }

        return min($activeUnits, (int) $type->inventory_target);
    }

    /**
     * Units of one type still allowed for an interval: capacity minus the distinct units already committed or live-held over it
     * (and minus units already planned in the current pass). Counting distinct busy units is exact when the confirmed units are
     * the ones in use, and conservative otherwise.
     */
    private function capacityLeft(int $typeId, Collection $ofType, int $busyCount, array $claimed, StayReservation $r): int
    {
        $plannedHere = collect($claimed)->filter(function ($intervals, $unitId) use ($ofType, $r) {
            if (! $ofType->contains('id', $unitId)) {
                return false;
            }
            foreach ($intervals as [$s, $e]) {
                if ($s < $r->ends_at && $e > $r->starts_at) {
                    return true;
                }
            }

            return false;
        })->count();

        return $this->capacity(StayUnitType::query()->find($typeId), $ofType->count()) - $busyCount - $plannedHere;
    }

    /** Whether one more unit of $typeId may be committed for [start, end) (staff assignment of an unallocated booking). */
    public function capacityAllowsOneMore(int $typeId, CarbonInterface $start, CarbonInterface $end, int|array|null $except = null): bool
    {
        $ofType = StayUnit::query()->where('stay_unit_type_id', $typeId)->where('is_active', true)->get(['id']);
        $busyCount = $this->blockingQuery($ofType->pluck('id'), $start, $end, $except)->lockForUpdate()->get(['stay_unit_id'])->pluck('stay_unit_id')->unique()->count();

        return $this->capacity(StayUnitType::query()->find($typeId), $ofType->count()) - $busyCount > 0;
    }

    /** Free counts for every period at once: [period_id => [type_id => n]] */
    public function availabilityMatrix(Event $event, Collection $periods): array
    {
        return $periods->mapWithKeys(fn (StayPeriod $p) => [$p->id => $this->availability($event, $p)])->all();
    }

    /**
     * Picks and locks free units for each requested type, all or nothing. MUST run inside a DB transaction that has already
     * locked the listing row (lockListings(), or the checkout's own listing lock).
     *
     * @param array<int, int> $request unit_type_id => quantity
     * @return array<int, list<StayUnit>> unit_type_id => locked free units (exactly the requested quantity)
     * @throws ValidationException(cart) when any type has fewer free units than requested
     */
    public function lockFreeUnits(Event $event, StayPeriod $period, array $request, int|array|null $exceptReservationId = null): array
    {
        $typeIds = array_keys(array_filter($request, fn ($q) => $q > 0));
        // Deterministic lock order (ascending unit id) across ALL requested types => no lock-order deadlocks between buyers.
        $units = StayUnit::query()->where('event_id', $event->id)->whereIn('stay_unit_type_id', $typeIds)->where('is_active', true)
            ->orderBy('id')->lockForUpdate()->get();
        $busy = $this->blockingQuery($units->pluck('id'), $period->starts_at, $period->ends_at, $exceptReservationId)
            ->pluck('stay_unit_id')->unique()->flip();

        $types = StayUnitType::query()->whereIn('id', $typeIds)->get(['id', 'inventory_target'])->keyBy('id');
        $picked = [];
        foreach ($request as $typeId => $qty) {
            $ofType = $units->where('stay_unit_type_id', $typeId);
            $busyCount = $ofType->filter(fn ($u) => $busy->has($u->id))->count();
            $allowed = max(0, $this->capacity($types->get($typeId), $ofType->count()) - $busyCount); // confirmed stock, not unit records
            $free = $ofType->reject(fn ($u) => $busy->has($u->id))->sortBy(fn ($u) => [$u->sort_order, $u->id])->values()->take($allowed);
            if ($free->count() < $qty) {
                $name = StayUnitType::query()->whereKey($typeId)->value('name') ?? 'this accommodation';
                throw ValidationException::withMessages(['cart' => $free->isEmpty()
                    ? "{$name} is fully booked for {$period->name}."
                    : "Only {$free->count()} {$name} ".($free->count() === 1 ? 'is' : 'are')." left for {$period->name}."]);
            }
            $picked[$typeId] = $free->take($qty)->all();
        }

        return $picked;
    }

    /** The immutable terms a reservation keeps whatever later happens to the listing. */
    public function snapshot(Event $event, StayPeriod $period, StayUnitType $type, ?StayRate $rate = null): array
    {
        return [
            'event_name' => $event->name,
            'venue' => $event->location,
            'period_key' => $period->key,
            'period_name' => $period->name,
            'timezone' => $period->timezone,
            'local_check_in' => $period->localStart()?->format('Y-m-d H:i'),
            'local_check_out' => $period->localEnd()?->format('Y-m-d H:i'),
            'nights' => $period->nights(),
            'unit_type_key' => $type->key,
            'unit_type_name' => $type->name,
            'capacity' => $type->capacityLabel(),
            'booking_terms' => trim(($event->booking_terms ?? '')."\n".($type->booking_terms ?? '')) ?: null,
            'rate_id' => $rate?->id,
        ];
    }

    /**
     * Holds the units of a placed order (checkout). Runs inside the order transaction; all or nothing.
     *
     * @param list<array{item: \App\Models\OrderItem, unit_index: int, type: StayUnitType, rate: StayRate}> $lines
     */
    public function holdForOrder(Order $order, Event $event, StayPeriod $period, array $lines, ?CarbonInterface $expiresAt): Collection
    {
        $request = [];
        foreach ($lines as $l) {
            $request[$l['type']->id] = ($request[$l['type']->id] ?? 0) + 1;
        }
        $picked = $this->lockFreeUnits($event, $period, $request);

        $created = collect();
        foreach ($lines as $l) {
            $unit = array_shift($picked[$l['type']->id]);
            $reservation = StayReservation::query()->create([
                'event_id' => $event->id,
                'order_id' => $order->id,
                'order_item_id' => $l['item']->id,
                'unit_index' => $l['unit_index'],
                'stay_unit_type_id' => $l['type']->id,
                'stay_unit_id' => $unit->id,
                'stay_period_id' => $period->id,
                'status' => StayReservation::HELD,
                'starts_at' => $period->starts_at,
                'ends_at' => $period->ends_at,
                'terms_snapshot' => $this->snapshot($event, $period, $l['type'], $l['rate']),
                'price' => $l['price'] ?? $l['rate']->amount, // the exact amount charged on the order line
                'currency' => $l['rate']->currency ?: 'EGP',
                'hold_expires_at' => $expiresAt,
                'booking_reference' => StayReservation::newReference(),
                'voucher_token' => StayReservation::newVoucherToken(),
                'source' => StayReservation::SOURCE_CHECKOUT,
            ]);
            StayActivity::record('hold_created', ['event_id' => $event->id, 'stay_reservation_id' => $reservation->id, 'order_id' => $order->id,
                'to_status' => StayReservation::HELD, 'properties' => ['unit' => $unit->code, 'hold_expires_at' => $expiresAt?->toIso8601String()]]);
            $created->push($reservation);
        }

        return $created;
    }

    /**
     * Payment is verified for $order: confirm its pending reservations exactly once, ONE BOOKING AT A TIME, all or nothing.
     *
     * A booking is every new-checkout row of the order together (or, for an imported historical line, the rows of that one order
     * item, which keeps its own handling). Under the unit lock the complete allocation is PLANNED first: a still-valid hold keeps
     * its unit, otherwise another free unit of the same type is chosen for the row's own purchased interval, and a unit is never
     * planned twice for overlapping rows. Only when every row of the booking has a unit is anything written. Otherwise the whole
     * booking goes to staff review (CONFLICT): the payment stays recorded, no new stock is consumed, no voucher is sent and
     * authorised staff are told once. Never overbooks, never refunds, never issues an admission ticket.
     *
     * Idempotent: confirmed / checked-in / conflict rows are left as they are, so duplicate callbacks, workers, admin saves and
     * retry commands converge on the same units and booking references.
     *
     * @return array{confirmed:int, reacquired:int, conflicts:int}
     */
    public function confirmForPaidOrder(Order $order): array
    {
        $out = ['confirmed' => 0, 'reacquired' => 0, 'conflicts' => 0];
        $pendingStatuses = [StayReservation::HELD, StayReservation::EXPIRED, StayReservation::RELEASED];
        if (! StayReservation::query()->where('order_id', $order->id)->whereIn('status', $pendingStatuses)->exists()) {
            return $out;
        }

        $newConflicts = [];
        // A reservation's listing never changes, so it is safe to read the ids before the transaction (no snapshot is opened).
        $listingIds = StayReservation::query()->where('order_id', $order->id)->distinct()->pluck('event_id');
        DB::transaction(function () use ($order, $pendingStatuses, $listingIds, &$out, &$newConflicts) {
            $this->lockListings($listingIds);
            $rows = StayReservation::query()->where('order_id', $order->id)->whereIn('status', $pendingStatuses)
                ->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return;
            }
            // Lock every candidate unit of the involved types (ascending id) before deciding anything.
            $units = StayUnit::query()->whereIn('stay_unit_type_id', $rows->pluck('stay_unit_type_id')->unique()->all())
                ->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            $pendingIds = $rows->pluck('id')->all();
            $claimed = []; // unit_id => list of [start, end] already planned in this pass

            $bookings = $rows->groupBy(fn (StayReservation $r) => $r->source === StayReservation::SOURCE_LEGACY ? 'item:'.$r->order_item_id : 'checkout');
            foreach ($bookings as $booking) {
                $plan = [];
                $trial = $claimed;
                foreach ($booking as $r) {
                    $unitId = $this->planUnit($r, $units, $pendingIds, $trial);
                    if ($unitId === null) {
                        $plan = null;
                        break;
                    }
                    $trial[$unitId][] = [$r->starts_at, $r->ends_at];
                    $plan[$r->id] = $unitId;
                }

                if ($plan === null) {
                    foreach ($booking as $r) {
                        $from = $r->status;
                        $r->forceFill(['status' => StayReservation::CONFLICT, 'stay_unit_id' => null, 'hold_expires_at' => null])->save();
                        StayActivity::record('paid_conflict', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id, 'order_id' => $order->id,
                            'from_status' => $from, 'to_status' => StayReservation::CONFLICT, 'actor_user_id' => null,
                            'properties' => ['reason' => 'booking_cannot_be_fully_allocated_after_payment', 'booking_rows' => $booking->count()]]);
                        $out['conflicts']++;
                        $newConflicts[] = $r;
                    }

                    continue;
                }

                $claimed = $trial;
                foreach ($booking as $r) {
                    $from = $r->status;
                    $unitId = $plan[$r->id];
                    $reacquired = $unitId !== $r->stay_unit_id || $from !== StayReservation::HELD
                        || ($r->hold_expires_at !== null && $r->hold_expires_at->lte(now()));
                    $r->forceFill(['status' => StayReservation::CONFIRMED, 'stay_unit_id' => $unitId, 'hold_expires_at' => null, 'confirmed_at' => now()])->save();
                    StayActivity::record($reacquired ? 'reacquired_and_confirmed' : 'confirmed', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id,
                        'order_id' => $order->id, 'from_status' => $from, 'to_status' => StayReservation::CONFIRMED, 'actor_user_id' => null,
                        'properties' => ['unit_id' => $unitId]]);
                    $reacquired ? $out['reacquired']++ : $out['confirmed']++;
                }
            }
        });

        if ($newConflicts) {
            app(\App\Services\Notifications\AdminNotifier::class)->stayConflict($order, count($newConflicts));
            \Illuminate\Support\Facades\Log::critical('Paid accommodation booking cannot be fully allocated: staff review required.', ['order_id' => $order->id, 'conflicts' => count($newConflicts)]);
        }

        return $out;
    }

    /**
     * One row's unit in a plan: its own still-valid unit first, else the first free unit of its type. "Free" means no committed or
     * live-held reservation outside this order's pending rows overlaps the row's purchased interval, and no unit already planned in
     * this pass overlaps it either.
     */
    private function planUnit(StayReservation $r, Collection $units, array $pendingIds, array $claimed): ?int
    {
        $overlapsPlan = function (int $unitId) use ($r, $claimed): bool {
            foreach ($claimed[$unitId] ?? [] as [$s, $e]) {
                if ($s < $r->ends_at && $e > $r->starts_at) {
                    return true;
                }
            }

            return false;
        };
        $ofType = $units->where('stay_unit_type_id', $r->stay_unit_type_id);
        $busy = $this->blockingQuery($ofType->pluck('id'), $r->starts_at, $r->ends_at, $pendingIds)->lockForUpdate()->pluck('stay_unit_id')->unique()->flip();
        $capacityLeft = $this->capacityLeft($r->stay_unit_type_id, $ofType, $busy->count(), $claimed, $r);
        if ($capacityLeft <= 0) {
            return null;
        }
        $candidates = $ofType->reject(fn ($u) => $busy->has($u->id) || $overlapsPlan($u->id));
        if ($r->stay_unit_id && $candidates->contains('id', $r->stay_unit_id)) {
            return (int) $r->stay_unit_id;
        }

        return $candidates->first()?->id;
    }

    /**
     * Releases the HELD units of an order that will not be paid (cancelled, rejected, expired). Exactly once: only HELD rows move,
     * confirmed stays are never touched by this, and another order's holds are never affected.
     */
    public function releaseHolds(Order $order, string $reason, string $to = StayReservation::RELEASED): int
    {
        $listingIds = StayReservation::query()->where('order_id', $order->id)->distinct()->pluck('event_id');
        if ($listingIds->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($order, $reason, $to, $listingIds) {
            $this->lockListings($listingIds);
            $rows = StayReservation::query()->where('order_id', $order->id)->where('status', StayReservation::HELD)->lockForUpdate()->get();
            foreach ($rows as $r) {
                $r->forceFill(['status' => $to, 'hold_expires_at' => null])->save();
                StayActivity::record($to === StayReservation::EXPIRED ? 'hold_expired' : 'hold_released', ['event_id' => $r->event_id,
                    'stay_reservation_id' => $r->id, 'order_id' => $order->id, 'from_status' => StayReservation::HELD, 'to_status' => $to,
                    'properties' => ['reason' => $reason]]);
            }

            return $rows->count();
        });
    }

    /** Keeps a still-valid hold alive for the payment window that starts after an approval. Never revives a lapsed hold. */
    public function extendHolds(Order $order, CarbonInterface $until): int
    {
        $listingIds = StayReservation::query()->where('order_id', $order->id)->distinct()->pluck('event_id');
        if ($listingIds->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($order, $until, $listingIds) {
            $this->lockListings($listingIds);

            return StayReservation::query()->where('order_id', $order->id)->where('status', StayReservation::HELD)
                ->where(fn ($q) => $q->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))
                ->where('source', StayReservation::SOURCE_CHECKOUT)
                ->update(['hold_expires_at' => $until]);
        });
    }

    /** Housekeeping: marks lapsed holds as expired. Correctness never depends on it (lapsed holds already stop blocking). */
    public function expireLapsedHolds(): int
    {
        $n = 0;
        StayReservation::query()->where('status', StayReservation::HELD)->whereNotNull('hold_expires_at')->where('hold_expires_at', '<=', now())
            ->orderBy('id')->each(function (StayReservation $r) use (&$n) {
                $updated = DB::transaction(function () use ($r) {
                    $this->lockListings([$r->event_id]);

                    return StayReservation::query()->whereKey($r->id)->where('status', StayReservation::HELD)
                        ->where('hold_expires_at', '<=', now())->update(['status' => StayReservation::EXPIRED]);
                });
                if ($updated) {
                    $n++;
                    StayActivity::record('hold_expired', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id, 'order_id' => $r->order_id,
                        'from_status' => StayReservation::HELD, 'to_status' => StayReservation::EXPIRED, 'actor_user_id' => null, 'properties' => ['reason' => 'hold_lapsed']]);
                }
            });

        return $n;
    }

    /** Hold expiry for a new pending order: payment deadline + grace (approval flows get the approval window instead). */
    public function holdExpiryFor(Order $order): ?CarbonInterface
    {
        if ($order->status === 'pending_approval') {
            return now()->addHours((int) config('accommodation.approval_hold_hours', 48));
        }
        $deadline = $order->paymentDeadlineAt();

        return ($deadline ?? now()->addMinutes(30))->copy()->addMinutes((int) config('accommodation.hold_grace_minutes', 15));
    }
}
