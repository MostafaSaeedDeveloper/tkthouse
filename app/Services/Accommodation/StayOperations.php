<?php

namespace App\Services\Accommodation;

use App\Models\Order;
use App\Models\StayActivity;
use App\Models\StayReservation;
use App\Models\StayUnit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff actions on a reservation. Physical handover/return only: these never touch an admission ticket, its status,
 * checked_in_at, QR, scan history or scanner counts. Every action locks the reservation row, checks the transition and
 * writes an audit entry; repeating an action that already happened is refused with the original record.
 */
class StayOperations
{
    /** action => [allowed from-statuses, to-status] */
    public const TRANSITIONS = [
        'check_in' => [[StayReservation::CONFIRMED], StayReservation::CHECKED_IN],
        'check_out' => [[StayReservation::CHECKED_IN], StayReservation::CHECKED_OUT],
        'cancel' => [[StayReservation::CONFIRMED, StayReservation::HELD, StayReservation::CONFLICT], StayReservation::CANCELLED],
        'no_show' => [[StayReservation::CONFIRMED], StayReservation::NO_SHOW],
    ];

    public function __construct(private readonly StayInventory $inventory)
    {
    }

    public function transition(StayReservation $reservation, string $action, User $actor, ?string $note = null): StayReservation
    {
        if (! isset(self::TRANSITIONS[$action])) {
            throw ValidationException::withMessages(['action' => 'Unknown action.']);
        }
        [$from, $to] = self::TRANSITIONS[$action];

        $result = DB::transaction(function () use ($reservation, $action, $actor, $note, $from, $to) {
            $this->inventory->lockListings([$reservation->event_id]); // lock order: listing, reservation, unit
            $r = StayReservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if ($action === 'check_in' && $r->status === StayReservation::CHECKED_IN) {
                $who = $r->activity()->where('action', 'check_in')->latest('id')->first()?->actor?->name ?? 'staff';
                throw ValidationException::withMessages(['action' => 'Already handed over on '.$r->checked_in_at?->format('j M Y, g:i A').' by '.$who.'.']);
            }
            if (! in_array($r->status, $from, true)) {
                throw ValidationException::withMessages(['action' => 'This booking is '.$r->statusLabel().'; that action is not possible now.']);
            }
            if ($action === 'check_in') {
                if (! $r->stay_unit_id) {
                    throw ValidationException::withMessages(['action' => 'Assign a unit before the handover.']);
                }
                if ($r->order && ! in_array($r->order->status, ['paid', 'partially_refunded'], true)) {
                    throw ValidationException::withMessages(['action' => 'The order is not paid.']);
                }
                // The unit must actually be free: a previous guest still checked in on it blocks the handover.
                StayUnit::query()->whereKey($r->stay_unit_id)->lockForUpdate()->first();
                $occupied = StayReservation::query()->where('stay_unit_id', $r->stay_unit_id)->where('id', '!=', $r->id)
                    ->where('status', StayReservation::CHECKED_IN)->first();
                if ($occupied) {
                    throw ValidationException::withMessages(['action' => 'Unit '.$r->unit?->code.' is still occupied (booking '.$occupied->booking_reference.' has not been checked out).']);
                }
            }

            $old = $r->status;
            $stamp = match ($to) {
                StayReservation::CHECKED_IN => ['checked_in_at' => now()],
                StayReservation::CHECKED_OUT => ['checked_out_at' => now()],
                StayReservation::CANCELLED => ['cancelled_at' => now(), 'hold_expires_at' => null],
                default => [],
            };
            $r->forceFill(['status' => $to] + $stamp)->save();
            StayActivity::record($action, ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id, 'order_id' => $r->order_id,
                'actor_user_id' => $actor->id, 'from_status' => $old, 'to_status' => $to, 'properties' => array_filter(['note' => $note])]);

            return $r;
        });

        return $result;
    }

    /**
     * Assigns (or moves) a reservation to a specific physical unit of the same type. Locks the unit, re-checks overlaps,
     * and resolves a paid CONFLICT into a confirmed stay (its voucher is then delivered once).
     */
    public function assignUnit(StayReservation $reservation, int $unitId, User $actor): StayReservation
    {
        $resolved = false;
        $r = DB::transaction(function () use ($reservation, $unitId, $actor, &$resolved) {
            $this->inventory->lockListings([$reservation->event_id]);
            $r = StayReservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (! in_array($r->status, [StayReservation::CONFIRMED, StayReservation::CONFLICT, StayReservation::HELD], true)) {
                throw ValidationException::withMessages(['unit' => 'Units can only be assigned to held, confirmed or review bookings.']);
            }
            $unit = StayUnit::query()->whereKey($unitId)->lockForUpdate()->first();
            if (! $unit || (int) $unit->event_id !== (int) $r->event_id || (int) $unit->stay_unit_type_id !== (int) $r->stay_unit_type_id || ! $unit->is_active) {
                throw ValidationException::withMessages(['unit' => 'Choose an active unit of the booked type on this listing.']);
            }
            if ($this->inventory->blockingQuery([$unit->id], $r->starts_at, $r->ends_at, $r->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['unit' => "Unit {$unit->code} is not free for this whole stay."]);
            }
            // The confirmed stock is the ceiling, whatever unit records exist.
            StayUnit::query()->where('stay_unit_type_id', $r->stay_unit_type_id)->where('is_active', true)->orderBy('id')->lockForUpdate()->get(['id']);
            if (! $this->inventory->capacityAllowsOneMore((int) $r->stay_unit_type_id, $r->starts_at, $r->ends_at, $r->id)) {
                throw ValidationException::withMessages(['unit' => 'The confirmed stock of this unit type is fully committed for this stay.']);
            }
            if ($r->status === StayReservation::CONFLICT && ! in_array($r->order?->status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages(['unit' => 'The order is no longer paid.']);
            }
            $old = $r->status;
            $resolved = $old === StayReservation::CONFLICT;
            $r->forceFill(['stay_unit_id' => $unit->id] + ($resolved ? ['status' => StayReservation::CONFIRMED, 'confirmed_at' => now()] : []))->save();
            StayActivity::record($resolved ? 'conflict_resolved' : 'unit_assigned', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id,
                'order_id' => $r->order_id, 'actor_user_id' => $actor->id, 'from_status' => $old, 'to_status' => $r->status,
                'properties' => ['unit' => $unit->code]]);

            return $r;
        });

        if ($resolved && $r->order) {
            app(\App\Services\TicketIssuanceService::class)->deliverStayVouchersLocked($r->order);
        }

        return $r;
    }

    /** Full refund of the order: not-yet-used stays are cancelled (units return to stock). Checked-in / out stays keep their history. */
    public function cancelForRefundedOrder(Order $order): int
    {
        $listingIds = StayReservation::query()->where('order_id', $order->id)->distinct()->pluck('event_id');

        return DB::transaction(function () use ($order, $listingIds) {
            $this->inventory->lockListings($listingIds);
            $rows = StayReservation::query()->where('order_id', $order->id)
                ->whereIn('status', [StayReservation::CONFIRMED, StayReservation::HELD, StayReservation::CONFLICT])->lockForUpdate()->get();
            foreach ($rows as $r) {
                $old = $r->status;
                $r->forceFill(['status' => StayReservation::CANCELLED, 'cancelled_at' => now(), 'hold_expires_at' => null])->save();
                StayActivity::record('cancelled_by_refund', ['event_id' => $r->event_id, 'stay_reservation_id' => $r->id, 'order_id' => $order->id,
                    'from_status' => $old, 'to_status' => StayReservation::CANCELLED, 'properties' => ['reason' => 'order_refunded']]);
            }

            return $rows->count();
        });
    }
}
