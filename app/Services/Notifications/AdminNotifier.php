<?php

namespace App\Services\Notifications;

use App\Models\Order;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Notifications\AdminAlert;
use App\Orders\OrderAccess;
use Illuminate\Support\Collection;

/**
 * Who gets a bell notification for what. Notifications are a convenience: whatever happens in here must never break the
 * action that triggered it (a checkout, a payment callback, an assignment), so every entry point swallows and reports errors.
 */
class AdminNotifier
{
    /** Staff = accounts with a role or direct permissions (customers have neither). */
    private function staff(): Collection
    {
        return User::query()->where('is_active', true)->where(fn ($q) => $q->whereHas('roles')->orWhereHas('permissions'))->get();
    }

    /** Staff who may see this order and are expected to act on it (orders.update) or own it (assigned to them). */
    private function orderAudience(Order $order, bool $needsUpdatePermission = true): Collection
    {
        return $this->staff()->filter(function (User $u) use ($order, $needsUpdatePermission) {
            if (! $u->can('orders.view') || ! $order->isVisibleTo($u)) {
                return false;
            }
            // Agents (restricted by assignment) only hear about orders that are assigned to them.
            if (OrderAccess::scoped($u) && ! $order->isAssignedTo($u)) {
                return false;
            }

            return (int) $order->assigned_user_id === $u->id || ! $needsUpdatePermission || $u->can('orders.update');
        })->values();
    }

    private function send(iterable $users, array $payload): void
    {
        foreach ($users as $user) {
            $user->notify(new AdminAlert($payload));
        }
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function orderUrl(Order $order): string
    {
        // Relative path: a notification created by a webhook/console process must not depend on APP_URL.
        return route('admin.orders.show', $order, false);
    }

    private function number(Order $order): string
    {
        return \App\Support\OrderPresenter::number($order);
    }

    private function who(Order $order): string
    {
        return trim((string) $order->customer?->full_name) ?: 'a customer';
    }

    private function money(Order $order): string
    {
        return number_format((float) $order->total_amount, 2).' EGP';
    }

    public function orderCreated(Order $order): void
    {
        $this->safely(function () use ($order) {
            $needsApproval = $order->status === 'pending_approval';
            $this->send($this->orderAudience($order), [
                'type' => $needsApproval ? 'order.needs_approval' : 'order.created',
                'icon' => $needsApproval ? 'fa-user-check' : 'fa-receipt',
                'title' => ($needsApproval ? 'Order waiting for approval' : 'New order').' · #'.$this->number($order),
                'body' => $this->who($order).' · '.$this->money($order),
                'url' => $this->orderUrl($order),
            ]);
        });
    }

    public function orderStatusChanged(Order $order, ?string $from): void
    {
        $this->safely(function () use ($order, $from) {
            if ($order->status === 'paid') {
                $this->send($this->orderAudience($order, false), [
                    'type' => 'order.paid', 'icon' => 'fa-circle-check',
                    'title' => 'Payment received · #'.$this->number($order),
                    'body' => $this->who($order).' · '.$this->money($order),
                    'url' => $this->orderUrl($order),
                ]);
            } elseif ($order->status === 'pending_approval' && $from !== null) {
                $this->send($this->orderAudience($order), [
                    'type' => 'order.needs_approval', 'icon' => 'fa-user-check',
                    'title' => 'Order waiting for approval · #'.$this->number($order),
                    'body' => $this->who($order).' · '.$this->money($order),
                    'url' => $this->orderUrl($order),
                ]);
            }
        });

        // Customer app push (queued after commit, deduplicated per order + status, off unless PUSH_ENABLED).
        app(\App\Services\Mobile\Push\CustomerPushNotifier::class)->orderStatusChanged($order, $from);
    }

    /** Assigning an order never creates a bell notification (kept as a no-op so existing callers stay valid). */
    public function orderAssigned(Order $order): void
    {
    }

    /** @param list<User> $users */
    public function orderAssignedTo(Order $order, array $users): void
    {
    }

    public function refundRequested(PaymentRefund $refund): void
    {
        $this->safely(function () use ($refund) {
            if (! $refund->awaiting_approval) {
                return;
            }
            $order = $refund->order_id ? Order::query()->find($refund->order_id) : null;
            $audience = $this->staff()->filter(fn (User $u) => $u->can('payments.refunds.approve') && (! $order || $order->isVisibleTo($u)));
            $this->send($audience, [
                'type' => 'refund.requested', 'icon' => 'fa-rotate-left',
                'title' => 'Refund waiting for approval'.($order ? ' · #'.$this->number($order) : ''),
                'body' => number_format((float) $refund->amount(), 2).' '.($refund->currency ?: 'EGP'),
                'url' => $order ? $this->orderUrl($order) : route('admin.payments.refunds', [], false),
            ]);
        });
    }

    /** Staff who may act on this refund: refund permission AND access to its order (assignment rules apply). */
    private function refundAudience(PaymentRefund $refund): Collection
    {
        $order = Order::query()->find($refund->order_id);

        return $this->staff()->filter(fn (User $u) => ($u->can('payments.refunds.create') || $u->can('payments.refunds.approve'))
            && $order && $order->isVisibleTo($u) && OrderAccess::canManage($order, $u));
    }

    /** A provider notification matched a refund: it is NOT a completion, so the wording asks for verification. */
    public function refundNotificationReceived(PaymentRefund $refund): void
    {
        $this->safely(function () use ($refund) {
            $order = Order::query()->find($refund->order_id);
            $this->send($this->refundAudience($refund), [
                'type' => 'refund.notification', 'icon' => 'fa-bell',
                'title' => 'Fawaterak refund notification — verify and confirm'.($order ? ' · #'.$this->number($order) : ''),
                'body' => 'Not completed yet: check the refund in Fawaterak, then record its reference and date.',
                'url' => route('admin.payments.refunds.show', $refund, false),
            ]);
        });
    }

    /** A refund event could not be matched / authenticated: only staff entitled to see it are told (no ids in the text). */
    public function refundNotificationUnmatched(\App\Models\WebhookEvent $event, string $why, ?PaymentRefund $refund = null): void
    {
        $this->safely(function () use ($event, $why, $refund) {
            $audience = $refund
                ? $this->refundAudience($refund)
                : $this->staff()->filter(fn (User $u) => $u->can('payments.refunds.approve') && ! OrderAccess::scoped($u));
            $this->send($audience, [
                'type' => 'refund.unmatched', 'icon' => 'fa-triangle-exclamation',
                'title' => 'Fawaterak refund notification needs review',
                'body' => mb_substr($why, 0, 160),
                'url' => $refund ? route('admin.payments.refunds.show', $refund, false) : route('admin.payments.webhooks', [], false),
            ]);
        });
    }

    /** A customer asked for their account to be deleted (website or app): staff who can see deletion requests. */
    public function accountDeletionRequested(\App\Models\AccountDeletionRequest $request): void
    {
        $this->safely(function () use ($request) {
            $audience = $this->staff()->filter(fn (User $u) => $u->can('account-deletions.view'));
            $this->send($audience, [
                'type' => 'account_deletion.requested', 'icon' => 'fa-user-xmark',
                'title' => 'Account deletion request · '.$request->reference(),
                'body' => $request->sourceLabel().' · '.$request->maskedEmail(),
                'url' => route('admin.account-deletions.show', $request, false),
            ]);
        });
    }

    /** Open requests past the handling period: one summary to staff who can process them (at most daily, see the command). */
    public function accountDeletionsOverdue(int $count, int $days): void
    {
        $this->safely(function () use ($count, $days) {
            $audience = $this->staff()->filter(fn (User $u) => $u->can('account-deletions.process'));
            $this->send($audience, [
                'type' => 'account_deletion.overdue', 'icon' => 'fa-hourglass-end',
                'title' => $count.' account deletion '.($count === 1 ? 'request is' : 'requests are').' overdue',
                'body' => 'Open for more than '.$days.' days.',
                'url' => route('admin.account-deletions.index', ['overdue' => 1], false),
            ]);
        });
    }
}
