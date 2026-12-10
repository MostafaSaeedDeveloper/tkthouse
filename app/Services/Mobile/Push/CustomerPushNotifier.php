<?php

namespace App\Services\Mobile\Push;

use App\Jobs\NotifyTicketsReady;
use App\Jobs\SendCustomerPush;
use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns order and event changes into customer push notifications. It only QUEUES work (after the database commit) and
 * never throws: a push problem can never affect an order, a payment or ticket issuance. Does nothing while push is off.
 */
class CustomerPushNotifier
{
    public function orderStatusChanged(Order $order, ?string $from): void
    {
        $this->safely(function () use ($order, $from) {
            $user = $this->orderOwner($order);
            if (! $user || $from === $order->status) {
                return;
            }
            $number = (string) $order->order_number;
            $route = '/account/orders/'.$number;
            $type = match (true) {
                $order->status === 'paid' => 'order.paid',
                $order->status === 'pending_payment' && $from === 'pending_approval' => 'order.approved',
                $order->status === 'rejected' => 'order.rejected',
                $order->status === 'canceled' && $from !== 'pending_payment' => 'order.canceled', // an unpaid order expiring is not news
                in_array($order->status, ['refunded', 'partially_refunded'], true) => 'order.refunded',
                default => null,
            };
            if ($type === null) {
                return;
            }
            // One push per order + status, however often the status is saved or a gateway calls back.
            SendCustomerPush::dispatch($user->id, $type.':'.$order->id.':'.$order->status, $type, $route, ['order' => $number]);

            if ($type === 'order.paid') {
                NotifyTicketsReady::dispatch($order->id)->delay(now()->addSeconds(20));
            }
        });
    }

    public function ticketsReady(Order $order): void
    {
        $this->safely(function () use ($order) {
            $user = $this->orderOwner($order);
            if (! $user) {
                return;
            }
            $event = $order->items()->with('event')->first()?->event;
            SendCustomerPush::dispatch($user->id, 'tickets.issued:'.$order->id, 'tickets.issued', '/tickets', ['event' => (string) ($event?->name ?? 'your event')]);
        });
    }

    /** Date, time or venue of an event changed: tell everyone holding a valid ticket for it (once per change). */
    public function eventChanged(Event $event): void
    {
        $this->safely(function () use ($event) {
            $fingerprint = substr(sha1(implode('|', [$event->event_date?->toDateString(), $event->end_date?->toDateString(), $event->event_time, $event->location])), 0, 12);
            foreach ($this->ticketHolders($event) as $userId) {
                SendCustomerPush::dispatch($userId, 'event.changed:'.$event->id.':'.$fingerprint, 'event.changed', '/events/'.$event->slug, ['event' => (string) $event->name]);
            }
        });
    }

    public function eventReminder(Event $event): int
    {
        $count = 0;
        $this->safely(function () use ($event, &$count) {
            foreach ($this->ticketHolders($event) as $userId) {
                SendCustomerPush::dispatch($userId, 'event.reminder:'.$event->id.':'.$event->event_date?->toDateString(), 'event.reminder', '/tickets', ['event' => (string) $event->name], 'reminders');
                $count++;
            }
        });

        return $count;
    }

    /** The customer account that owns an order (same rule as the website's "my orders"). */
    public function orderOwner(Order $order): ?User
    {
        if ($order->owner_unverified) {
            return null;
        }
        if ($order->user_id) {
            return User::query()->find($order->user_id);
        }
        $email = mb_strtolower((string) $order->customer?->email);

        return $email === '' ? null : User::query()->whereNotNull('email_verified_at')->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    /** @return list<int> accounts owning paid orders with tickets for this event */
    private function ticketHolders(Event $event): array
    {
        $orders = Order::query()->whereIn('status', ['paid', 'partially_refunded'])
            ->whereHas('items', fn ($q) => $q->where('event_id', $event->id))
            ->whereIn('id', IssuedTicket::query()->select('order_id'))
            ->with('customer')->get();

        return $orders->map(fn (Order $o) => $this->orderOwner($o)?->id)->filter()->unique()->values()->all();
    }

    private function safely(callable $fn): void
    {
        if (! config('push.enabled')) {
            return;
        }
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning('Customer push could not be queued.', ['error' => $e->getMessage()]);
        }
    }
}
