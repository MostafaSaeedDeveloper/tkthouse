<?php

namespace App\Services\Mobile\Checkout;

use App\Http\Resources\Api\V1\Money;
use App\Models\CheckoutRouting;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\MobileCheckoutRequest;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Checkout\CheckoutPricing;
use App\Services\Checkout\CheckoutSelection;
use App\Services\Checkout\OrderPlacementService;
use App\Services\Checkout\Quote;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\Routing\CheckoutRoutingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The app's checkout, built ONLY from the website's checkout services — there is no second pricing or ordering engine:
 *
 *   selection / limits / couples / availability  → CheckoutSelection::build()
 *   prices, timed discounts, promo, fees, total   → CheckoutPricing::quote()   (EventTicket::currentPrice())
 *   payment methods + agent/account routing       → CheckoutRoutingService (methodsWithoutReservation / reserve / methods)
 *   order creation (locks, re-validation, price   → OrderPlacementService::place()  with origin "mobile_app"
 *   check, promo usage, approval, routing, items)
 *
 * What is mobile-specific is only the transport: items arrive as ticket-type ids + quantities instead of a session cart,
 * the routing reservation is bound to the customer instead of a browser session, and an Idempotency-Key replaces the
 * session's "already submitted" marker.
 */
class MobileCheckoutService
{
    public const ORIGIN = 'mobile_app';

    public function __construct(
        private readonly CheckoutSelection $selection,
        private readonly CheckoutPricing $pricing,
        private readonly OrderPlacementService $placement,
        private readonly CheckoutRoutingService $routing,
        private readonly PaymentGatewayManager $gateways,
    ) {
    }

    public function findEvent(string $slug): Event
    {
        $event = Event::query()->where('slug', $slug)->whereIn('status', ['active', Event::ENDED])->first();
        if (! $event) {
            throw ValidationException::withMessages(['event' => 'This event is not available.']);
        }

        return $event;
    }

    /**
     * Ticket-type ids + quantities → the website's per-person units. Repeated rows are merged first (as the website does
     * for its encoded cart) so splitting a ticket across rows cannot bypass the per-order maximum; zero rows are ignored.
     *
     * @param array<int, array{ticket_type_id?: mixed, quantity?: mixed}> $items
     * @return array{event_id: int, event_name: string, requires_approval: bool, units: array<int, array<string, mixed>>}
     */
    public function selection(Event $event, array $items): array
    {
        $requested = collect($items)
            ->filter(fn ($row) => is_array($row))
            ->map(fn ($row) => ['ticket_id' => (int) ($row['ticket_type_id'] ?? 0), 'qty' => (int) ($row['quantity'] ?? 0)])
            ->filter(fn ($row) => $row['ticket_id'] > 0 && $row['qty'] > 0)
            ->groupBy('ticket_id')
            ->map(fn ($rows, $ticketId) => ['ticket_id' => (int) $ticketId, 'qty' => (int) $rows->sum('qty')])
            ->values();

        return $this->selection->build($event, $requested);
    }

    /** Read-only: never creates an order, reserves stock or routing, increments a promo or contacts a gateway. */
    public function quote(Event $event, array $items, ?string $promoCode): array
    {
        $selection = $this->selection($event, $items);
        $units = collect($selection['units']);
        $quote = $this->pricing->quote($event, $units, $this->cleanPromo($promoCode));

        return $this->present($event, $selection, $quote);
    }

    /** @return array<string, mixed> the quote as the app shows it (money as strings, computed here only) */
    public function present(Event $event, array $selection, Quote $quote): array
    {
        $units = collect($selection['units']);
        $ticketIds = $units->groupBy(fn ($u) => (int) $u['ticket_id'])->keys()->values();
        $tickets = EventTicket::query()->whereIn('id', $ticketIds)->get()->keyBy('id');

        // Quote::lines are grouped by ticket id in unit order: pair them back with their ids.
        $lines = collect($quote->lines)->values()->map(fn (array $line, int $i) => [
            'ticket_type_id' => (int) $ticketIds[$i],
            'name' => $line['name'],
            'quantity' => (int) $line['count'],
            'unit_price' => Money::of($line['unit_price']),
            'total' => Money::of($line['total']),
            'is_couple' => (bool) $line['is_couple'],
        ])->all();

        $seen = [];
        $holders = $units->values()->map(function (array $unit, int $index) use (&$seen) {
            $id = (int) $unit['ticket_id'];
            $seen[$id] = ($seen[$id] ?? 0) + 1;

            return [
                'index' => $index,
                'ticket_type_id' => $id,
                'ticket_name' => (string) $unit['ticket_name'],
                'is_couple' => (bool) ($unit['is_couple'] ?? false),
                'position' => $seen[$id],
                'fixed_gender' => in_array($unit['gender'] ?? null, ['male', 'female'], true) ? $unit['gender'] : null,
            ];
        })->all();

        return [
            'event' => ['slug' => $event->slug, 'name' => (string) $event->name, 'requires_approval' => (bool) $selection['requires_approval']],
            'lines' => $lines,
            'holders' => $holders,
            'people' => $quote->people,
            'subtotal' => Money::of($quote->subtotal),
            'discount' => $quote->discount > 0 ? Money::of($quote->discount) : null,
            'promo' => $quote->promo ? ['code' => $quote->promo->code, 'discount' => Money::of($quote->discount)] : null,
            'fees' => array_map(fn (array $fee) => [
                'name' => $fee['name'],
                'type' => $fee['fee_type'] === 'percentage' ? 'percentage' : 'fixed',
                'rate' => $fee['fee_type'] === 'percentage' ? (float) $fee['value'] : null,
                'amount' => Money::of($fee['amount']),
            ], $quote->fees),
            'fees_total' => Money::of($quote->feesTotal),
            'total' => Money::of($quote->total),
            'currency' => Money::CURRENCY,
            'quoted_at' => now()->toIso8601String(),
            'price_valid_until' => $this->priceValidUntil($tickets, $quote)?->toIso8601String(),
        ];
    }

    /**
     * Online payment methods the customer may choose now. With agent routing on, a reservation bound to THIS customer is
     * taken (or reused) exactly as the website does for a browser session, and its opaque token returned.
     *
     * @return array{requires_approval: bool, methods: array<int, array<string, mixed>>, checkout_token: ?string}
     */
    public function paymentMethods(Event $event, User $user, ?string $previousToken): array
    {
        if ((bool) $event->requires_booking_approval) {
            return ['requires_approval' => true, 'methods' => [], 'checkout_token' => null];
        }

        $token = null;
        if ($this->routing->enabled()) {
            $mine = $previousToken && $this->ownsReservation($previousToken, $user) ? $previousToken : null;
            $reservation = $this->routing->reserve($mine, self::routingSession($user));
            $methods = $reservation ? $this->routing->methods($reservation) : collect();
            $token = $reservation?->token;
        } else {
            $methods = $this->routing->methodsWithoutReservation();
        }

        return [
            'requires_approval' => false,
            'methods' => $this->presentMethods($methods),
            'checkout_token' => $token,
        ];
    }

    /** @param Collection<int, PaymentMethod> $methods */
    public function presentMethods(Collection $methods): array
    {
        // v1 of the app takes online (hosted) payments only; manual methods stay on the website.
        return $methods->filter(fn (PaymentMethod $m) => $this->gateways->isOnline($m))->values()->map(fn (PaymentMethod $m) => [
            'code' => (string) $m->code,
            'name' => trim((string) ($m->checkout_label ?: $m->name)),
            'description' => $m->checkout_description ?: null,
            'is_default' => (bool) $m->is_default,
        ])->all();
    }

    /**
     * Places the order through OrderPlacementService (the website's own code path), once per Idempotency-Key.
     *
     * @param array{event: string, items: array, promo_code?: ?string, buyer: array, attendees: array, payment_method?: ?string, expected_total: mixed, checkout_token?: ?string} $input
     * @return array{0: Order, 1: bool} [order, replayed]
     */
    public function placeOrder(User $user, string $idempotencyKey, array $input): array
    {
        $hash = $this->requestHash($input);

        if ($replay = $this->replay($user, $idempotencyKey, $hash)) {
            return [$replay, true];
        }

        $event = $this->findEvent((string) $input['event']);
        $rules = app(MobileCheckoutRules::class);

        $errors = [];
        $buyer = $attendees = null;
        $selection = null;
        try {
            $selection = $this->selection($event, (array) $input['items']);
        } catch (ValidationException $e) {
            throw $e; // the selection itself is no longer valid: nothing else matters
        }
        $units = collect($selection['units']);

        try {
            $buyer = $rules->buyer((array) ($input['buyer'] ?? []), $user, 'buyer.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        try {
            $attendees = $rules->attendees((array) ($input['attendees'] ?? []), $units->count(), $units->pluck('gender')->all());
        } catch (ValidationException $e) {
            $errors = array_merge($errors, $e->errors());
        }

        $requiresApproval = (bool) $event->requires_booking_approval;
        $methodCode = null;
        if (! $requiresApproval) {
            $methodCode = trim((string) ($input['payment_method'] ?? ''));
            if ($methodCode === '') {
                $errors['payment_method'] = ['Please choose a payment method.'];
            } elseif (! $this->methodAllowed($methodCode)) {
                $errors['payment_method'] = ['The selected payment method is not available.'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $routingToken = null;
        if (! $requiresApproval && $this->routing->enabled()) {
            $candidate = (string) ($input['checkout_token'] ?? '');
            // A reservation taken for somebody else is treated as missing (OrderPlacementService then refuses with 409).
            $routingToken = $candidate !== '' && $this->ownsReservation($candidate, $user) ? $candidate : null;
        }

        $promo = $this->cleanPromo($input['promo_code'] ?? null);
        $affiliate = ((int) ($user->referred_by_user_id ?? 0)) ?: null;

        $order = DB::transaction(function () use ($user, $idempotencyKey, $hash, $event, $units, $buyer, $attendees, $promo, $methodCode, $input, $affiliate, $routingToken) {
            $order = $this->placement->place(
                $user, $event, $units, $buyer, $attendees, $promo, $methodCode,
                (float) $input['expected_total'], $affiliate, $routingToken, self::ORIGIN,
            );

            MobileCheckoutRequest::create([
                'user_id' => $user->id, 'idempotency_key' => $idempotencyKey, 'request_hash' => $hash, 'order_id' => $order->id,
            ]);

            return $order;
        });

        return [$order, false];
    }

    /** The order an earlier request with this key created, or null. A key reused for a different request is refused. */
    public function replay(User $user, string $key, string $hash): ?Order
    {
        $previous = MobileCheckoutRequest::query()->where('user_id', $user->id)->where('idempotency_key', $key)
            ->where('created_at', '>=', now()->subHours((int) config('mobile.checkout.idempotency_ttl_hours', 48)))
            ->first();

        if (! $previous) {
            return null;
        }

        if (! hash_equals($previous->request_hash, $hash)) {
            throw new IdempotencyConflict();
        }

        return $previous->order_id ? Order::query()->find($previous->order_id) : null;
    }

    public function requestHash(array $input): string
    {
        $items = collect((array) ($input['items'] ?? []))
            ->filter(fn ($r) => is_array($r) && (int) ($r['quantity'] ?? 0) > 0)
            ->map(fn ($r) => [(int) ($r['ticket_type_id'] ?? 0), (int) ($r['quantity'] ?? 0)])
            ->sortBy(fn ($r) => $r[0])->values()->all();

        $canonical = [
            'event' => (string) ($input['event'] ?? ''),
            'items' => $items,
            'promo' => $this->cleanPromo($input['promo_code'] ?? null),
            'buyer' => array_map(fn ($v) => trim((string) $v), array_intersect_key((array) ($input['buyer'] ?? []), array_flip(['full_name', 'email', 'phone']))),
            'attendees' => array_map(fn ($a) => array_map(fn ($v) => trim((string) $v), array_intersect_key((array) $a, array_flip(['name', 'email', 'phone', 'gender', 'social_profile']))), array_values((array) ($input['attendees'] ?? []))),
            'method' => (string) ($input['payment_method'] ?? ''),
            'total' => number_format((float) ($input['expected_total'] ?? 0), 2, '.', ''),
        ];
        ksort($canonical['buyer']);
        foreach ($canonical['attendees'] as &$row) {
            ksort($row);
        }

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE));
    }

    public static function routingSession(User $user): string
    {
        return 'api:user:'.$user->id;
    }

    private function ownsReservation(string $token, User $user): bool
    {
        $r = CheckoutRouting::query()->where('token', $token)->first(['session_hash']);

        return $r !== null && hash_equals((string) $r->session_hash, hash('sha256', self::routingSession($user)));
    }

    /** Routing off: the website's list decides. Routing on: the reservation decides inside place() (409 when it changed). */
    private function methodAllowed(string $code): bool
    {
        $method = PaymentMethod::query()->where('code', $code)->first();
        if (! $method || ! $this->gateways->isOnline($method)) {
            return false;
        }

        return $this->routing->enabled() || $this->routing->methodsWithoutReservation()->contains('code', $code);
    }

    private function cleanPromo(mixed $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        return $code !== '' ? $code : null;
    }

    /** When a running timed discount ends, a scheduled one starts, or the promo expires — the quote is stale after that. */
    private function priceValidUntil(Collection $tickets, Quote $quote): ?\Carbon\CarbonInterface
    {
        $moments = collect();
        foreach ($tickets as $ticket) {
            if ($ticket->discount_type && $ticket->discount_value) {
                if ($ticket->discount_starts_at && $ticket->discount_starts_at->isFuture()) {
                    $moments->push($ticket->discount_starts_at);
                }
                if ($ticket->discount_ends_at && $ticket->discount_ends_at->isFuture()) {
                    $moments->push($ticket->discount_ends_at);
                }
            }
        }
        if ($quote->promo?->ends_at && $quote->promo->ends_at->isFuture()) {
            $moments->push($quote->promo->ends_at);
        }

        return $moments->sort()->first();
    }
}
