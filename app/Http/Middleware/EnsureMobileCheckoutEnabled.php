<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mobile booking is off unless MOBILE_CHECKOUT_ENABLED=true (config/mobile.php). The website checkout is never affected. */
class EnsureMobileCheckoutEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mobile.checkout.enabled')) {
            $message = 'Booking in the app is not available yet. Please book on the website.';

            return $request->is('api/*')
                ? response()->json(['message' => $message, 'code' => 'checkout_disabled'], 503)->header('Cache-Control', 'no-store')
                : response($message, 503)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
