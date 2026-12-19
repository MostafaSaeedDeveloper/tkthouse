<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\TicketIssuanceService;

class OrderObserver
{
    /** The merchant account an order was pinned to only changes through PaymentAccountSwitcher (audited). */
    public function updating(Order $order): void
    {
        if ($order->isDirty('integration_account_id') && $order->getOriginal('integration_account_id') !== null && ! \App\Services\Payments\Routing\PaymentAccountSwitcher::switching()) {
            throw new \LogicException('Order payment account is immutable; use the audited switch action.');
        }
    }

    /** Bell notifications (never allowed to affect the order itself: see AdminNotifier). */
    public function created(Order $order): void
    {
        app(\App\Services\Notifications\AdminNotifier::class)->orderCreated($order);
    }

    public function updated(Order $order): void
    {
        $notifier = app(\App\Services\Notifications\AdminNotifier::class);
        if ($order->wasChanged('status')) {
            $notifier->orderStatusChanged($order, $order->getOriginal('status'));
        }
        if ($order->wasChanged('assigned_user_id')) {
            $notifier->orderAssigned($order);
        }
        if ($order->wasChanged('status')) {
            $this->syncStayHolds($order);
        }
    }

    /** A soft-deleted unpaid order gives its held units back (confirmed stays are never touched by this). */
    public function deleted(Order $order): void
    {
        if ($order->status !== 'paid') {
            $this->stays(fn ($inventory) => $inventory->releaseHolds($order, 'order_deleted'), $order);
        }
    }

    /**
     * Accommodation holds follow the order: released once when it will not be paid, kept alive for the payment window after
     * an approval, and a FULL refund cancels the not-yet-used stays (partial refunds are left to staff). Ticket orders without
     * reservations are a single indexed lookup and nothing else.
     */
    private function syncStayHolds(Order $order): void
    {
        $this->stays(function (\App\Services\Accommodation\StayInventory $inventory) use ($order) {
            $status = (string) $order->status;
            if (in_array($status, ['canceled', 'cancelled', 'rejected', 'failed', 'expired'], true)) {
                $inventory->releaseHolds($order, 'order_'.$status);
            } elseif ($status === 'pending_payment' && ($deadline = $order->paymentDeadlineAt())) {
                $inventory->extendHolds($order, $deadline->copy()->addMinutes((int) config('accommodation.hold_grace_minutes', 15)));
            } elseif ($status === 'refunded') {
                app(\App\Services\Accommodation\StayOperations::class)->cancelForRefundedOrder($order);
            }
        }, $order);
    }

    private function stays(callable $fn, ?Order $order = null): void
    {
        if ($order && ! \App\Models\StayReservation::query()->where('order_id', $order->id)->exists()) {
            return;
        }
        $fn(app(\App\Services\Accommodation\StayInventory::class));
    }

    public function saved(Order $order): void
    {
        if (! $this->isPaid($order)) {
            return;
        }

        if ($order->wasChanged('status')) {
            app(\App\Orders\OrderAssignmentService::class)->snapshotSale($order);
        }

        app(TicketIssuanceService::class)->issueIfPaid($order);
    }

    private function isPaid(Order $order): bool
    {
        return $order->status === 'paid';
    }
}
