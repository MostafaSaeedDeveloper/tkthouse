<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Mobile\Checkout\MobileCheckoutService;
use App\Services\Mobile\Checkout\PaymentHandoff;
use App\Services\Mobile\Checkout\PaymentStatePresenter;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\Routing\OfferedMethods;
use App\Services\Payments\Routing\PaymentAccountResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paying for one of MY orders from the app: open (or re-open after a failure) the hosted payment page, and read the
 * authoritative payment state afterwards. The app never learns the order's payment_link_token, gateway keys or
 * transaction ids, and nothing the app says can mark an order paid.
 */
class OrderPaymentController extends Controller
{
    public function __construct(private readonly PaymentStatePresenter $state)
    {
    }

    /** GET /me/orders/{orderNumber}/payment-methods — online methods this order can be paid with now. */
    public function methods(Request $request, string $orderNumber, MobileCheckoutService $checkout): JsonResponse
    {
        $order = $this->mine($request, $orderNumber);

        return response()->json(['data' => [
            'can_pay' => $this->state->canPay($order),
            'current' => (string) $order->payment_method ?: null,
            'methods' => $this->state->canPay($order) ? $checkout->presentMethods($this->offered($order)) : [],
        ]])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /me/orders/{orderNumber}/payment-session — a single-use link (10 min) that opens the website's hosted payment
     * flow for this order in the in-app browser. Calling it again after a failed/cancelled payment is the retry.
     */
    public function session(Request $request, string $orderNumber, PaymentHandoff $handoff, PaymentGatewayManager $gateways): JsonResponse
    {
        $data = $request->validate(['payment_method' => ['nullable', 'string', 'max:100']]);
        $order = $this->mine($request, $orderNumber);

        if ($order->status === 'paid') {
            return $this->error('already_paid', 'This order is already paid.', 409, $this->state->payload($order));
        }
        if ($this->state->expireIfNeeded($order)) {
            $order->refresh();

            return $this->error('payment_expired', 'The time to pay for this order has run out, so it was cancelled. Please book again.', 409, $this->state->payload($order));
        }
        if (! $this->state->canPay($order)) {
            return $this->error('not_payable', 'This order cannot be paid online right now.', 409, $this->state->payload($order));
        }

        $code = (string) ($data['payment_method'] ?? $order->payment_method);
        $method = $this->offered($order)->firstWhere('code', $code);
        if (! $method || ! $gateways->isOnline($method)) {
            return $this->error('validation_failed', 'The selected payment method is not available.', 422, ['errors' => ['payment_method' => ['The selected payment method is not available.']]]);
        }

        return response()->json(['data' => $handoff->create($order, $request->user(), (string) $method->code) + [
            'order_number' => (string) $order->order_number,
            'payment_method' => (string) $method->code,
        ]])->header('Cache-Control', 'no-store');
    }

    /** GET /me/orders/{orderNumber}/payment-status — verified with the gateway server-side when still unpaid. */
    public function status(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->state->refresh($this->mine($request, $orderNumber));

        return response()->json(['data' => $this->state->payload($order)])->header('Cache-Control', 'no-store');
    }

    private function mine(Request $request, string $orderNumber): Order
    {
        return Order::query()->ownedByCustomer($request->user())->where('order_number', $orderNumber)->firstOrFail();
    }

    /** Exactly the list PaymentController::methodsFor() offers on the website payment page for this order. */
    private function offered(Order $order)
    {
        return app(OfferedMethods::class)->for(app(PaymentAccountResolver::class)->forOrder($order));
    }

    private function error(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + ($extra && ! isset($extra['errors']) ? ['data' => $extra] : $extra), $status)
            ->header('Cache-Control', 'no-store');
    }
}
