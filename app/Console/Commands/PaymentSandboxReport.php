<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Ticket;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

/**
 * B2 evidence for a gateway SANDBOX run on staging: prints, for one synthetic order, what the server recorded — attempts,
 * webhook deliveries (with signature status and dedupe), tickets — and checks the "never twice" rules. Read-only.
 * Refuses to run in production: real orders are never inspected with it.
 */
class PaymentSandboxReport extends Command
{
    protected $signature = 'payments:sandbox-report {order_number}';

    protected $description = 'Staging only: evidence of one sandbox payment (attempts, webhooks, tickets, duplicate checks)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing: this command is for staging sandbox runs only.');

            return self::FAILURE;
        }

        $order = Order::withTrashed()->where('order_number', (string) $this->argument('order_number'))->first();
        if (! $order) {
            $this->error('No such order.');

            return self::FAILURE;
        }

        $this->line("Order {$order->order_number}: status={$order->status} total={$order->total_amount} paid_at=".($order->paid_at ?? '-'));

        $attempts = PaymentAttempt::query()->where('order_id', $order->id)->orderBy('id')->get();
        $this->table(['attempt', 'provider', 'method', 'status', 'amount', 'currency', 'transaction', 'needs_review'], $attempts->map(fn ($a) => [
            $a->id, $a->provider, $a->method_code, $a->status, $a->amount, $a->currency, $a->transaction_id ?: '-', data_get($a->meta, 'needs_review', '-'),
        ])->all());

        $events = WebhookEvent::query()->where('order_id', $order->id)->orWhereIn('payment_attempt_id', $attempts->pluck('id'))->orderBy('id')->get();
        $this->table(['webhook', 'type', 'signature', 'processing', 'deliveries', 'received_at'], $events->map(fn ($e) => [
            $e->id, $e->event_type, $e->signature_status, $e->processing_status, $e->deliveries, $e->received_at,
        ])->all());

        $tickets = Ticket::withTrashed()->where('order_id', $order->id)->get();
        $expected = (int) $order->items()->sum('quantity');
        $checks = [
            'at most one paid attempt' => $attempts->where('status', 'paid')->count() <= 1,
            'tickets only if paid' => $order->status === 'paid' || $tickets->isEmpty(),
            'tickets issued once (count = seats)' => $order->status !== 'paid' || $tickets->count() === $expected,
            'ticket numbers unique' => $tickets->pluck('ticket_number')->unique()->count() === $tickets->count(),
            'no invalid-signature event was processed' => $events->where('signature_status', 'invalid')->where('processing_status', 'processed')->isEmpty(),
        ];
        foreach ($checks as $what => $ok) {
            $this->line(($ok ? '  ok   ' : '  FAIL ').$what);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
