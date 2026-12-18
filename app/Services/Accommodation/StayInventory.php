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
    /** Overlapping blocking reservations (valid holds, confirmed, checked in) for the given units and interval. */
    public function blockingQuery(iterable $unitIds, CarbonInterface $start, CarbonInterface $end, ?int $exceptReservationId = null)
    {
        $now = now();

        return StayReservation::query()
            ->whereIn('stay_unit_id', collect($unitIds)->all())
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->when($exceptReservationId, fn ($q) => $q->where('id', '!=', $exceptReservationId))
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

        return $units->reject(fn ($u) => $busy->has($u->id))->groupBy('stay_unit_type_id')->map->count()->all();
    }

    /** Free counts for every period at once: [period_id => [type_id => n]] */
    public function availabilityMatrix(Event $event, Collection $periods): array
    {
        return $periods->mapWithKeys(fn (StayPeriod $p) => [$p->id => $this->availability($event, $p)])->all();
    }

    /**
     * Picks and locks free units for each requested type, all or nothing. MUST run inside a DB transaction.
     *
     * @param array<int, int> $request unit_type_id => quantity
     * @return array<int, list<StayUnit>> unit_type_id => locked free units (exactly the requested quantity)
     * @throws ValidationException(cart) when any type has fewer free units than requested
     */
    public function lockFreeUnits(Event $event, StayPeriod $period, array $request, ?int $exceptReservationId = null): array
    {
        $typeIds = array_keys(array_filter($request, fn ($q) => $q > 0));
        // Deterministic lock order (ascending unit id) across ALL requested types => no lock-order deadlocks between buyers.
        $units = StayUnit::query()->where('event_id', $event->id)->whereIn('stay_unit_type_id', $typeIds)->where('is_active', true)
            ->orderBy('id')->lockForUpdate()->get();
        $busy = $this->blockingQuery($units->pluck('id'), $period->starts_at, $period->ends_at, $exceptReservationId)
            ->pluck('stay_unit_id')->unique()->flip();

        $picked = [];
        foreach ($request as $typeId => $qty) {
            $free = $units->where('stay_unit_type_id', $typeId)->reject(fn ($u) => $busy->has($u->id))->sortBy(fn ($u) => [$u->sort_order, $u->id])->values();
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
     * Payment is verified for $order: confirm each of its reservations exactly once. A hold that expired or was released is
     * re-acquired (same unit when still free, otherwise another free unit of the same type) under the unit lock. When no unit
     * is free the reservation becomes CONFLICT: money stays recorded, the voucher is suppressed and staff are told. Never overbooks.
     *
     * Idempotent: confirmed / checked-in / conflict rows are left as they are, so duplicate callbacks, workers, admin saves and
     * retry commands converge on the same units and booking references.
     *
     * @return array{confirmed:int, reacquired:int, conflicts:int}
     */
    public function confirmForPaidOrder(Order $order): array
    {
        $out = ['confirmed' => 0, 'reacquired' => 0, 'conflicts' => 0];
        $pending = StayReservation::query()->where('order_id', $order->id)
            ->whereIn('status', [StayReservation::HELD, StayReservation::EXPIRED, StayReservation::RELEASED])->pluck('id');
        if ($pending->isEmpty()) {
            return $out;
        }

        $newConflicts = [];
        DB::transaction(function () use ($order, &$out, &$newConflicts) {
            $rows = StayReservation::query()->where('order_id', $order->id)
                ->whereIn('status', [StayReservation::HELD, StayReservation::EXPIRED, StayReservation::RELEASED])
                ->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return;
            }
            // Lock every candidate unit of the involved types (ascending id) before deciding anything.
            $typeIds = $rows->pluck('stay_unit_type_id')->unique()->all();
            $units = StayUnit::query()->whereIn('stay_unit_type_id', $typeIds)->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            // Each row is saved before the next one is evaluated, so the conflict query already sees units assigned in this pass.
            foreach ($rows as $r) {
                $from = $r->status;
                $keep = $r->stay_unit_id && $r->unit?->is_active
                    && ! $this->blockingQuery([$r->stay_unit_id], $r->starts_at, $r->ends_at, $r->id)->exists();

                if ($keep) {
                    $unitId = $r->stay_unit_id;
                } else {
                    $busy = $this->blockingQuery($units->where('stay_unit_type_id', $r->stay_unit_type_id)->pluck('id'), $r->starts_at, $r->ends_at, $r->id)
                        ->pluck('stay_unit_id')->unique()->flip();
                    $free = $units->where('stay_unit_type_id', $r->stay_unit_type_id)
                        ->reject(fn ($u) => $busy->has($u->id))->first();
                    $unitId = $free?->id;
                }

                if ($unitId === null) {
                    $r->forceFill(['status' => StayReservation::CONFLICT, 'stay_unit_id' => null, 'hold_expires_at' => null])->save();
                    StayActivity::record('paid_conflict', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id, 'order_id' => $order->id,
                        'from_status' => $from, 'to_status' => StayReservation::CONFLICT, 'actor_user_id' => null,
                        'properties' => ['reason' => 'no_free_unit_after_payment']]);
                    $out['conflicts']++;
                    $newConflicts[] = $r;

                    continue;
                }

                $reacquired = $unitId !== $r->stay_unit_id || $from !== StayReservation::HELD;
                $r->forceFill(['status' => StayReservation::CONFIRMED, 'stay_unit_id' => $unitId, 'hold_expires_at' => null, 'confirmed_at' => now()])->save();
                StayActivity::record($reacquired ? 'reacquired_and_confirmed' : 'confirmed', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id,
                    'order_id' => $order->id, 'from_status' => $from, 'to_status' => StayReservation::CONFIRMED, 'actor_user_id' => null,
                    'properties' => ['unit_id' => $unitId]]);
                $reacquired ? $out['reacquired']++ : $out['confirmed']++;
            }
        });

        if ($newConflicts) {
            app(\App\Services\Notifications\AdminNotifier::class)->stayConflict($order, count($newConflicts));
            \Illuminate\Support\Facades\Log::critical('Paid accommodation booking has no free unit: staff review required.', ['order_id' => $order->id, 'conflicts' => count($newConflicts)]);
        }

        return $out;
    }

    /**
     * Releases the HELD units of an order that will not be paid (cancelled, rejected, expired). Exactly once: only HELD rows move,
     * confirmed stays are never touched by this, and another order's holds are never affected.
     */
    public function releaseHolds(Order $order, string $reason, string $to = StayReservation::RELEASED): int
    {
        return DB::transaction(function () use ($order, $reason, $to) {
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
        return StayReservation::query()->where('order_id', $order->id)->where('status', StayReservation::HELD)
            ->where(fn ($q) => $q->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now()))
            ->where('source', StayReservation::SOURCE_CHECKOUT)
            ->update(['hold_expires_at' => $until]);
    }

    /** Housekeeping: marks lapsed holds as expired. Correctness never depends on it (lapsed holds already stop blocking). */
    public function expireLapsedHolds(): int
    {
        $n = 0;
        StayReservation::query()->where('status', StayReservation::HELD)->whereNotNull('hold_expires_at')->where('hold_expires_at', '<=', now())
            ->orderBy('id')->each(function (StayReservation $r) use (&$n) {
                $updated = StayReservation::query()->whereKey($r->id)->where('status', StayReservation::HELD)
                    ->where('hold_expires_at', '<=', now())->update(['status' => StayReservation::EXPIRED]);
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
