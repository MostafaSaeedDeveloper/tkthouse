<?php

namespace App\Services\Mobile\Checkout;

use App\Models\Order;
use App\Services\Payments\PaymentService;
use App\Services\PendingPaymentExpiryService;
use App\Support\SystemSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The payment state the app shows after the hosted payment page. Authoritative: before answering, a still-unpaid order
 * with a payment attempt is checked with the gateway through PaymentService::refresh() — the same server-side inquiry
 * (and the same 2-second throttle key) the website confirmation page uses. Nothing the app reports is ever trusted.
 *
 * state() mirrors CheckoutController::confirmationState() (private): PaymentStatePresenterParityTest compares both.
 */
class PaymentStatePresenter
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {
    }

    public function refresh(Order $order): Order
    {
        if ($order->status === 'pending_payment' && $order->paymentAttempts()->exists() && Cache::add('order-refresh:'.$order->id, 1, 2)) {
            try {
                $this->payments->refresh($order);
            } catch (\Throwable $e) {
                Log::warning('Mobile payment status refresh failed.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
            $order->refresh();
        }

        return $order;
    }

    /** paid | review | closed | failed | unpaid | pending | other — same meaning as on the website confirmation page. */
    public function state(Order $order): string
    {
        $attempts = $order->paymentAttempts()->with('failedWebhookEvent')->latest('id')->get();
        $latest = $attempts->first();
        $hasOpen = $attempts->contains(fn ($a) => $a->displayStatus() === 'initiated');

        return match (true) {
            $order->status === 'paid' => 'paid',
            $order->status === 'pending_approval' => 'review',
            in_array($order->status, ['canceled', 'rejected'], true) => 'closed',
            $order->status === 'pending_payment' && $latest?->displayStatus() === 'failed' && ! $hasOpen => 'failed',
            $order->status === 'pending_payment' && $latest === null => 'unpaid',
            $order->status === 'pending_payment' => 'pending',
            default => 'other',
        };
    }

    /** The moment PaymentController::guard() would cancel the unpaid order (same timeout source). */
    public function deadline(Order $order): ?\Carbon\CarbonInterface
    {
        return $order->paymentDeadlineAt(SystemSettings::pendingPaymentTimeoutMinutes());
    }

    /** Can the customer (re)open the hosted payment page for this order right now? */
    public function canPay(Order $order): bool
    {
        $deadline = $this->deadline($order);

        return $order->status === 'pending_payment'
            && (bool) $order->payment_link_token
            && ($deadline === null || $deadline->isFuture());
    }

    /** @return array<string, mixed> */
    public function payload(Order $order): array
    {
        $state = $this->state($order);
        $deadline = $this->deadline($order);
        $ticketsReady = $order->status === 'paid' && $order->tickets_generated_at !== null && $order->issuedTickets()->exists();

        return [
            'order_number' => (string) $order->order_number,
            'state' => $state,
            'order_status' => (string) $order->status,
            'tickets_ready' => $ticketsReady,
            'payment_deadline_at' => $deadline?->toIso8601String(),
            'can_pay' => in_array($state, ['unpaid', 'failed', 'pending'], true) && $this->canPay($order),
            // While an attempt is open the gateway may still confirm it: the app keeps polling instead of offering a new one.
            'poll_after_seconds' => $state === 'pending' ? 3 : null,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /** Same expiry the website payment page applies before opening the gateway (PaymentController::guard). */
    public function expireIfNeeded(Order $order): bool
    {
        return $order->status === 'pending_payment'
            && app(PendingPaymentExpiryService::class)->expireOrderIfNeeded($order->loadMissing('customer'), SystemSettings::pendingPaymentTimeoutMinutes());
    }
}
