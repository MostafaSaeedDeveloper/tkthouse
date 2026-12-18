<?php

namespace App\Services\Mobile\Checkout;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Opens the website's own hosted-payment flow from the app without handing the app the order's payment_link_token.
 *
 * The app receives a short-lived, single-use, signed URL to /app/pay/{order}. Opened in the in-app browser (Custom Tabs /
 * SFSafariViewController), that page marks the browser session as allowed to view this order (GuestOrderAccess::grant,
 * as the website does for the browser that placed an order) and redirects to the existing
 * front.orders.payment.gateway route — so PaymentController's guard, expiry and PaymentService::start(), the gateway
 * callbacks/webhooks and ticket issuance are all exactly the website's.
 */
class PaymentHandoff
{
    private const PREFIX = 'mobile-pay-handoff:';

    /** @return array{url: string, expires_at: string} */
    public function create(Order $order, User $user, string $methodCode): array
    {
        $ttl = max(1, (int) config('mobile.checkout.handoff_ttl_minutes', 10));
        $expires = now()->addMinutes($ttl);
        $nonce = Str::random(48);

        Cache::put(self::PREFIX.hash('sha256', $nonce), [
            'order_id' => $order->id, 'user_id' => $user->id, 'method' => $methodCode,
        ], $expires);

        return [
            'url' => URL::temporarySignedRoute('mobile.payment.handoff', $expires, ['orderNumber' => $order->order_number, 'nonce' => $nonce]),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /** @return array{order_id: int, user_id: int, method: string}|null single use: a second call returns null */
    public function consume(string $nonce): ?array
    {
        $record = Cache::pull(self::PREFIX.hash('sha256', $nonce));

        return is_array($record) ? $record : null;
    }
}
