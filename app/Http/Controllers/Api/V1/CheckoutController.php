<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Services\Auth\GuestOrderAccess;
use App\Services\Checkout\StaffEmailNotAllowed;
use App\Services\Mobile\Checkout\IdempotencyConflict;
use App\Services\Mobile\Checkout\MobileBuyerIdentity;
use App\Services\Mobile\Checkout\MobileCheckoutRules;
use App\Services\Mobile\Checkout\MobileCheckoutService;
use App\Services\Payments\Routing\ReservationInvalid;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Booking & checkout for the app (Phase 2). Every rule, price and order comes from the website's checkout services
 * (see MobileCheckoutService); this controller only translates HTTP <-> those services and maps their errors to
 * stable machine codes for the app.
 */
class CheckoutController extends Controller
{
    public function __construct(private readonly MobileCheckoutService $checkout)
    {
    }

    /** POST /checkout/quote — read-only price of a selection (promo included). Creates nothing. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate($this->selectionRules() + ['promo_code' => ['nullable', 'string', 'max:50']]);

        try {
            $event = $this->checkout->findEvent($data['event']);
            $quote = $this->checkout->quote($event, $data['items'], $data['promo_code'] ?? null);
        } catch (ValidationException $e) {
            return $this->selectionError($e) ?? throw $e;
        }

        return response()->json(['data' => $quote])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /checkout/buyer — checks the buyer block. Signed in: validated against the account. Guest: an e-mail code is
     * sent (the website's verification step) and the app completes it with POST /auth/otp/verify, which returns a token.
     */
    public function buyer(Request $request, MobileCheckoutRules $rules, MobileBuyerIdentity $identity): JsonResponse
    {
        $request->validate([
            'full_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
        ]);

        $buyer = $rules->buyer($request->only(['full_name', 'email', 'phone']), $request->user());

        if ($request->user()) {
            return response()->json(['data' => ['status' => 'ready', 'buyer' => $this->buyerOut($buyer)]])->header('Cache-Control', 'no-store');
        }

        // Probing e-mails through this step is throttled per client, like the website's verification step.
        $key = 'api-checkout-verify:'.($request->ip() ?? 'x');
        if (RateLimiter::tooManyAttempts($key, 8)) {
            return $this->error('too_many_requests', 'Too many attempts. Please wait a while and try again.', 429);
        }
        RateLimiter::hit($key, 3600);

        try {
            $result = $identity->startVerification($buyer, $request->ip());
        } catch (StaffEmailNotAllowed $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        } catch (LockTimeoutException) {
            return $this->error('try_again', 'Please try again in a moment.', 429);
        }

        if ($result['status'] === 'limited') {
            return $this->error('too_many_requests', 'Too many codes requested. Please wait a while and try again.', 429);
        }
        if ($result['status'] === 'cooldown') {
            return $this->error('otp_cooldown', 'A code was just sent. Use it, or wait a few seconds before asking for another.', 429)->header('Retry-After', '30');
        }

        return response()->json(['data' => [
            'status' => 'verification_required',
            'challenge_id' => $result['challenge_id'],
            'email_masked' => GuestOrderAccess::mask($buyer['email']),
            'expires_in' => 600,
            'resend_after' => 30,
            'buyer' => $this->buyerOut($buyer),
        ], 'message' => 'To keep your booking safe, confirm this email with the code we sent. Your booking details are kept.'])
            ->header('Cache-Control', 'no-store');
    }

    /** GET /checkout/payment-methods?event=slug[&checkout_token=] — online methods offered right now (no keys, no URLs). */
    public function paymentMethods(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', 'max:255'],
            'checkout_token' => ['nullable', 'string', 'max:100'],
        ]);

        $event = $this->checkout->findEvent($data['event']);
        $result = $this->checkout->paymentMethods($event, $request->user(), $data['checkout_token'] ?? null);

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /checkout/orders — places the order once per Idempotency-Key. A retry with the same key and body answers with
     * the order created the first time (200, replayed: true); the same key with a different body is refused (409).
     */
    public function placeOrder(Request $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if (! preg_match('/^[A-Za-z0-9_\-]{16,100}$/', $key)) {
            return $this->error('idempotency_key_required', 'Send a unique Idempotency-Key header (16-100 letters, digits, - or _) with every new order.', 400);
        }

        $data = $request->validate($this->selectionRules() + [
            'promo_code' => ['nullable', 'string', 'max:50'],
            'buyer' => ['required', 'array'],
            'buyer.full_name' => ['nullable', 'string', 'max:255'],
            'buyer.email' => ['nullable', 'string', 'max:255'],
            'buyer.phone' => ['nullable', 'string', 'max:255'],
            'attendees' => ['present', 'array', 'max:100'],
            'attendees.*' => ['array'],
            'attendees.*.name' => ['nullable', 'string', 'max:255'],
            'attendees.*.email' => ['nullable', 'string', 'max:255'],
            'attendees.*.phone' => ['nullable', 'string', 'max:255'],
            'attendees.*.gender' => ['nullable', 'string', 'max:20'],
            'attendees.*.social_profile' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:100'],
            'expected_total' => ['required', 'numeric', 'min:0'],
            'checkout_token' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $request->user();

        // One placement at a time per customer: a double tap or a parallel retry waits for the first and then replays it.
        $lock = Cache::lock('api-checkout:'.$user->id, 30);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return $this->error('checkout_in_progress', 'Your order is already being processed. Please wait a moment.', 429);
        }

        try {
            [$order, $replayed] = $this->checkout->placeOrder($user, $key, $data);
        } catch (IdempotencyConflict) {
            return $this->error('idempotency_key_reused', 'This Idempotency-Key was already used for a different order.', 409);
        } catch (UniqueConstraintViolationException) {
            // Another process stored this key first (its order committed, ours rolled back): answer with that one.
            [$order, $replayed] = [$this->checkout->replay($user, $key, $this->checkout->requestHash($data)), true];
            if (! $order) {
                return $this->error('checkout_in_progress', 'Your order is already being processed. Please wait a moment.', 429);
            }
        } catch (ReservationInvalid $e) {
            return $this->error('payment_options_changed', $this->first($e, 'The payment options changed. Please choose a payment method again.'), 409);
        } catch (ValidationException $e) {
            return $this->selectionError($e) ?? throw $e;
        } finally {
            $lock->release();
        }

        return $this->orderResponse($request, $order, $replayed);
    }

    private function orderResponse(Request $request, Order $order, bool $replayed): JsonResponse
    {
        $order->load(['items.event', 'customer', 'paymentAttempts', 'issuedTickets.dashboardTicket', 'issuedTickets.orderItem.event', 'issuedTickets.order.customer']);

        $next = match (true) {
            $order->status === 'pending_approval' => 'await_approval',
            $order->status === 'pending_payment' && (bool) $order->payment_link_token => 'pay',
            default => 'none',
        };

        return response()->json(['data' => [
            'order' => OrderResource::make($order)->detailed()->resolve($request),
            'next_action' => $next,
            'replayed' => $replayed,
        ]], $replayed ? 200 : 201)->header('Cache-Control', 'no-store');
    }

    private function selectionRules(): array
    {
        return [
            'event' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.ticket_type_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }

    /** Selection / price problems are not field errors: the app goes back to the ticket step (409) with a reason code. */
    private function selectionError(ValidationException $e): ?JsonResponse
    {
        $errors = $e->errors();

        if (isset($errors['price_changed'])) {
            return $this->error('price_changed', $this->first($e, 'The price changed. Please review your order.'), 409);
        }
        if (isset($errors['cart']) || isset($errors['tickets']) || isset($errors['event'])) {
            return $this->error('selection_unavailable', $this->first($e, 'Your selection is no longer available.'), 409, ['errors' => $errors]);
        }

        return null;
    }

    private function buyerOut(array $buyer): array
    {
        return [
            'full_name' => trim($buyer['first_name'].($buyer['last_name'] !== '-' ? ' '.$buyer['last_name'] : '')),
            'email' => $buyer['email'],
            'phone' => $buyer['phone'],
        ];
    }

    private function first(ValidationException $e, string $fallback): string
    {
        return (string) (collect($e->errors())->flatten()->first() ?: $fallback);
    }

    private function error(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + $extra, $status)->header('Cache-Control', 'no-store');
    }
}
