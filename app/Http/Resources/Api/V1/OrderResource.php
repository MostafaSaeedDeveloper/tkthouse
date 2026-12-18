<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Invoices\InvoiceService;
use App\Support\CustomerPortal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer's own order (read-only). Status labels come from CustomerPortal — the same mapping as the website portal.
 * Never included: payment link tokens, gateway references/transaction ids, attempt internals, assignment, affiliate,
 * statistics flags, admin notes or routing data.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    private bool $detailed = false;

    public function detailed(): static
    {
        $this->detailed = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        [$statusLabel, $statusVariant] = CustomerPortal::orderBadge((string) $this->status);
        [$paymentLabel, $paymentVariant] = CustomerPortal::paymentBadge($this->resource);
        $event = CustomerPortal::eventOf($this->resource);
        $deadline = $this->paymentDeadlineAt();

        $data = [
            'order_number' => (string) $this->order_number,
            'status' => (string) $this->status,
            'status_label' => $statusLabel,
            'status_variant' => $statusVariant,
            'payment_status' => ['label' => $paymentLabel, 'variant' => $paymentVariant],
            'placed_at' => $this->created_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'payment_deadline_at' => $deadline?->toIso8601String(),
            'payment_overdue' => $deadline !== null && $deadline->isPast(),
            // True while the hosted payment page can be (re)opened from the app: POST /me/orders/{n}/payment-session.
            'can_pay' => app(\App\Services\Mobile\Checkout\PaymentStatePresenter::class)->canPay($this->resource),
            'event' => $event ? EventRefResource::make($event)->resolve($request) : null,
            'tickets_count' => $this->relationLoaded('issuedTickets') ? $this->issuedTickets->count() : null,
            'people_count' => $this->relationLoaded('items') ? $this->items->count() : null,
            'total' => Money::of($this->total_amount),
        ];

        if (! $this->detailed) {
            return $data;
        }

        $subtotal = $this->subtotal_amount ?? ($this->relationLoaded('items') ? $this->items->sum('line_total') : null);

        return $data + [
            'pricing' => [
                'subtotal' => Money::of($subtotal),
                'discount' => (float) $this->discount_amount > 0 ? Money::of($this->discount_amount) : null,
                'promo_code' => $this->promo_code ?: null,
                'fees' => $this->feeLines((float) ($subtotal ?? 0)),
                'total' => Money::of($this->total_amount),
            ],
            'payment_method' => $this->paymentMethodLabel(),
            'items' => $this->items->map(fn ($item) => [
                'ticket_type' => str_contains((string) $item->ticket_name, ' - ') ? trim((string) substr(strstr((string) $item->ticket_name, ' - '), 3)) : (string) $item->ticket_name,
                'quantity' => (int) $item->quantity,
                'unit_price' => Money::of($item->ticket_price),
                'line_total' => Money::of($item->line_total),
                'holder' => ['name' => $item->holder_name, 'email' => $item->holder_email, 'phone' => $item->holder_phone],
            ])->values(),
            'tickets' => TicketResource::collection($this->issuedTickets)->resolve($request),
            'invoice_available' => app(InvoiceService::class)->isInvoiceable($this->resource),
        ];
    }

    private function paymentMethodLabel(): ?string
    {
        $code = (string) $this->payment_method;
        if ($code === '') {
            return null;
        }

        $method = PaymentMethod::query()->where('code', $code)->first(['name', 'checkout_label']);

        return $method ? trim((string) ($method->checkout_label ?: $method->name)) : null;
    }

    /**
     * Fee lines as charged at checkout. Orders placed before `fees_breakdown` existed have no breakdown: for those a single
     * "Fees" line carries the server-side difference between the stored total and subtotal − discount, so the summary still
     * reconciles. The app never calculates money itself.
     *
     * @return list<array{name: string, amount: array{amount: string, currency: string}, derived?: bool}>
     */
    private function feeLines(float $subtotal): array
    {
        $fees = collect((array) $this->fees_breakdown)->filter(fn ($f) => is_array($f))->map(fn (array $fee) => [
            'name' => (string) ($fee['name'] ?? 'Fee'),
            'amount' => Money::of($fee['amount'] ?? 0),
        ])->values()->all();

        if ($fees === []) {
            $difference = round((float) $this->total_amount - ($subtotal - (float) $this->discount_amount), 2);
            if ($difference > 0) {
                $fees[] = ['name' => 'Fees', 'amount' => Money::of($difference), 'derived' => true];
            }
        }

        return $fees;
    }
}
