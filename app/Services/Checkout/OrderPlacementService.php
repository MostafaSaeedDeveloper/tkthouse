<?php

namespace App\Services\Checkout;

use App\Models\Customer;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Support\SystemSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Creates the order for a validated checkout. Everything that affects money is recomputed here. */
class OrderPlacementService
{
    public function __construct(
        private readonly CheckoutSelection $selection,
        private readonly CheckoutPricing $pricing,
    ) {
    }

    /**
     * @param Collection<int, array<string, mixed>> $units units stored in the session (only ticket ids/counts are trusted)
     * @param array{first_name: string, last_name: string, email: string, phone?: ?string} $buyer
     * @param array<int, array<string, string>> $attendees one entry per unit, same order
     * @param float|null $expectedTotal total the customer saw on the review step; a different current total aborts the order
     */
    public function place(User $user, Event $event, Collection $units, array $buyer, array $attendees, ?string $promoCode, ?string $methodCode, ?float $expectedTotal = null, ?int $affiliateUserId = null, ?string $routingToken = null, ?string $origin = null): Order
    {
        return DB::transaction(function () use ($user, $event, $units, $buyer, $attendees, $promoCode, $methodCode, $expectedTotal, $affiliateUserId, $routingToken, $origin) {
            // Same lock, same order as archiving/deleting an event: they either finish first (this checkout is refused) or wait for
            // this order to commit (they then see its history). The status is read again under the lock, not trusted from the page.
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->first();
            if (! $locked || ! $this->selection->isEventBookable($locked)) {
                throw ValidationException::withMessages(['cart' => 'Booking is closed for this event.']);
            }
            $event = $locked;

            // Every rule is checked again against current data, and prices are the current ones.
            $fresh = $this->selection->revalidate($event, $units, lockTickets: true);
            $freshUnits = collect($fresh['units']);

            $isStay = ($fresh['kind'] ?? null) === \App\Services\Accommodation\StaySelection::KIND;

            if (! $isStay && $freshUnits->count() !== count($attendees)) {
                throw ValidationException::withMessages(['attendees' => 'Please fill attendee data for all selected tickets.']);
            }

            $quote = $this->pricing->quote($event, $freshUnits, $promoCode, lockPromo: true);

            if ($expectedTotal !== null && abs($quote->total - $expectedTotal) > 0.009) {
                throw ValidationException::withMessages(['price_changed' => 'The price changed while you were checking out. Please review your order again.']);
            }

            $quote->promo?->increment('used_count');

            $requiresApproval = (bool) $event->requires_booking_approval;
            $customer = $this->customerFor($user, $buyer);

            // Provisional reservation (routing on, online checkout): consumed HERE, inside the order transaction, under the
            // assignment_state lock. Invalid/expired/conflicting => ReservationInvalid: no order, the customer re-chooses.
            $routing = app(\App\Services\Payments\Routing\CheckoutRoutingService::class);
            $decision = (! $requiresApproval && $routing->enabled()) ? $routing->consume($routingToken, $methodCode, true) : null;

            $order = $this->createOrder($user, $customer, $quote, $requiresApproval, $methodCode, $promoCode, $affiliateUserId, $decision['account_id'] ?? null, $origin);
            if ($decision) {
                $routing->finalize($decision, $order); // binds the reservation, assigns the agent, advances the FINAL pointer
            } else {
                app(\App\Orders\OrderAssignmentService::class)->assignOnCreate($order); // never throws; unassigned on any problem
            }

            if ($isStay) {
                // Booking contact only: no admission attendee data per bed. One order item per physical unit (the existing
                // "one item per expanded unit" convention), each explicitly on the stay path, then all units held or none.
                $this->placeStay($order, $event, $fresh, $freshUnits, $buyer);
                $freshUnits = collect();
            }

            foreach ($freshUnits->values() as $index => $unit) {
                $attendee = $attendees[$index];

                $order->items()->create([
                    'event_id' => $event->id,
                    'event_ticket_id' => $unit['ticket_id'] ?? null, // the ticket type this sale came from; the text below stays as the historical snapshot
                    'ticket_id' => null,
                    'ticket_name' => self::snapshotName((string) $unit['event_name'], (string) $unit['ticket_name']),
                    'ticket_price' => $unit['ticket_price'],
                    'quantity' => 1,
                    'line_total' => (float) $unit['ticket_price'],
                    'holder_name' => trim((string) $attendee['name']),
                    'holder_email' => trim((string) $attendee['email']),
                    'holder_phone' => trim((string) $attendee['phone']),
                    'holder_gender' => in_array($unit['gender'] ?? null, ['male', 'female'], true) ? $unit['gender'] : (string) $attendee['gender'],
                    'holder_social_profile' => trim((string) ($attendee['social_profile'] ?? '')) ?: null,
                ]);
            }

            activity('orders')
                ->performedOn($order)
                ->causedBy($user)
                ->withProperties([
                    'to_status' => $order->status,
                    'total_amount' => (float) $order->total_amount,
                    'subtotal' => $quote->subtotal,
                    'discount' => $quote->discount,
                    'fees_total' => $quote->feesTotal,
                ])
                ->log('Order submitted');

            return $order;
        });
    }

    private function placeStay(Order $order, Event $event, array $fresh, Collection $units, array $buyer): void
    {
        $period = \App\Models\StayPeriod::query()->where('event_id', $event->id)->findOrFail((int) $fresh['period_id']);
        $types = \App\Models\StayUnitType::query()->where('event_id', $event->id)->whereIn('id', $units->pluck('stay_unit_type_id'))->get()->keyBy('id');
        $rates = \App\Models\StayRate::query()->where('event_id', $event->id)->where('stay_period_id', $period->id)->get()->keyBy('stay_unit_type_id');
        $name = trim($buyer['first_name'].' '.($buyer['last_name'] === '-' ? '' : $buyer['last_name']));

        $lines = [];
        foreach ($units->values() as $unit) {
            $type = $types->get((int) $unit['stay_unit_type_id']);
            $item = $order->items()->create([
                'item_type' => \App\Models\OrderItem::TYPE_STAY,
                'event_id' => $event->id,
                'event_ticket_id' => null,
                'ticket_id' => null,
                'ticket_name' => self::snapshotName($event->name, (string) $unit['ticket_name']),
                'ticket_price' => $unit['ticket_price'],
                'quantity' => 1,
                'line_total' => (float) $unit['ticket_price'],
                'holder_name' => $name,
                'holder_email' => $buyer['email'],
                'holder_phone' => $buyer['phone'] ?? null,
            ]);
            $lines[] = ['item' => $item, 'unit_index' => 1, 'type' => $type, 'rate' => $rates->get($type->id), 'price' => (float) $unit['ticket_price']];
        }

        $inventory = app(\App\Services\Accommodation\StayInventory::class);
        $inventory->holdForOrder($order, $event, $period, $lines, $inventory->holdExpiryFor($order));
    }

    private function createOrder(User $user, Customer $customer, Quote $quote, bool $requiresApproval, ?string $methodCode, ?string $promoCode, ?int $affiliateUserId, ?int $accountId = null, ?string $origin = null): Order
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                return Order::create([
                    'customer_id' => $customer->id,
                    'user_id' => $user->id,
                    'affiliate_user_id' => $affiliateUserId,
                    'promo_code_id' => $quote->promo?->id,
                    'promo_code' => $quote->promo?->code,
                    'discount_amount' => $quote->discount,
                    'subtotal_amount' => $quote->subtotal,
                    'fees_breakdown' => $quote->fees,
                    'order_number' => $this->orderNumber(),
                    'status' => $requiresApproval ? 'pending_approval' : 'pending_payment',
                    'requires_approval' => $requiresApproval,
                    'payment_method' => $requiresApproval ? 'pending_review' : (string) $methodCode,
                    'payment_link_token' => $requiresApproval ? null : Str::random(40),
                    'payment_timeout_started_at' => $requiresApproval ? null : now(),
                    'payment_timeout_minutes' => $requiresApproval ? null : SystemSettings::pendingPaymentTimeoutMinutes(),
                    'total_amount' => $quote->total,
                    'integration_account_id' => $accountId,
                    'origin' => \App\Support\OrderOrigin::normalize($origin) ?? ($affiliateUserId ? 'affiliate' : \App\Support\OrderOrigin::ORGANIC),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Order number collision under concurrency: draw another one.
                if ($attempt === 4) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('Could not allocate an order number.');
    }

    /** yymmdd + 4 random digits, as before. */
    private function orderNumber(): string
    {
        do {
            $candidate = now()->format('ymd').str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (Order::query()->where('order_number', $candidate)->exists());

        return $candidate;
    }

    /**
     * The customer record is keyed by email. Only the account owner's own record is updated from the form;
     * for any other email an existing record is reused untouched, so one user can't rewrite another's contact details.
     */
    private function customerFor(User $user, array $buyer): Customer
    {
        $values = [
            'first_name' => $buyer['first_name'],
            'last_name' => $buyer['last_name'],
            'phone' => $buyer['phone'] ?? null,
        ];

        if (strcasecmp((string) $user->email, (string) $buyer['email']) === 0) {
            return Customer::updateOrCreate(['email' => $buyer['email']], $values);
        }

        return Customer::firstOrCreate(['email' => $buyer['email']], $values);
    }

    /**
     * "Event - Ticket" as stored on the order item (a varchar(255) column). Event and ticket names may each be up to 255 characters in the
     * admin, so the combined text is capped here instead of letting MySQL reject the whole order ("data too long"). Normal names are untouched.
     */
    public static function snapshotName(string $event, string $ticket): string
    {
        return mb_substr($event.' - '.$ticket, 0, 255);
    }
}
