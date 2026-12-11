<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Mobile\Push\CustomerPushNotifier;
use App\Services\TicketIssuanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** After a payment: waits until the website has issued all tickets of the order, then pushes "your tickets are ready". */
class NotifyTicketsReady implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 12;

    public function __construct(public int $orderId)
    {
        $this->onQueue(config('push.queue', 'push'));
        $this->afterCommit();
    }

    public function handle(TicketIssuanceService $issuance, CustomerPushNotifier $notifier): void
    {
        $order = Order::query()->find($this->orderId);
        if (! $order || ! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            return;
        }
        if (! $issuance->isComplete($order)) {
            $this->release(60); // issuance is retried by orders:retry-ticket-issuance; check again later

            return;
        }
        $notifier->ticketsReady($order);
    }
}
