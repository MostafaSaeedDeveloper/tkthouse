<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Auth\GuestOrderAccess;
use App\Services\Mobile\Checkout\PaymentHandoff;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * GET /app/pay/{orderNumber}?nonce=…&expires=…&signature=… — opened by the app in the in-app browser.
 *
 * Valid only with Laravel's URL signature, before it expires, once (the nonce is consumed), and only while the order is
 * still unpaid. It then grants THIS browser session access to the order (GuestOrderAccess, as the website does for the
 * browser that placed it, so the website confirmation page can be shown after the gateway) and redirects to the existing
 * website route front.orders.payment.gateway. Nothing else is added to the payment flow.
 */
class PaymentHandoffController extends Controller
{
    public function __invoke(Request $request, string $orderNumber, PaymentHandoff $handoff): BaseResponse
    {
        $record = $handoff->consume((string) $request->query('nonce', ''));
        $order = $record ? Order::query()->whereKey($record['order_id'])->first() : null;

        if (! $order || $order->order_number !== $orderNumber || (int) $order->user_id !== (int) $record['user_id']) {
            return $this->page('This payment link has expired or was already used. Please return to the TKT House app and tap “Pay now” again.', 410);
        }

        if ($order->status !== 'pending_payment' || ! $order->payment_link_token) {
            GuestOrderAccess::grant($order);

            return redirect()->route('front.checkout.confirmation', $order->order_number)->withHeaders($this->headers());
        }

        GuestOrderAccess::grant($order);

        return redirect()->route('front.orders.payment.gateway', [
            'order' => $order, 'token' => $order->payment_link_token, 'method' => $record['method'],
        ])->withHeaders($this->headers());
    }

    private function page(string $message, int $status): Response
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>TKT House</title>'
            .'<style>body{font-family:system-ui,sans-serif;background:#0b0b0f;color:#f5f5f7;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:24px;text-align:center}p{max-width:420px;line-height:1.5}</style>'
            .'</head><body><p>'.e($message).'</p></body></html>';

        return response($html, $status)->withHeaders($this->headers());
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex'];
    }
}
