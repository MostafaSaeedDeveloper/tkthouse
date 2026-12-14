<?php

use App\Http\Controllers\Api\V1\Account\AccountController;
use App\Http\Controllers\Api\V1\Account\DeviceController;
use App\Http\Controllers\Api\V1\Account\DocumentController;
use App\Http\Controllers\Api\V1\Auth\OtpLoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordLoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\TokenController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderPaymentController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\Staff\StaffAuthController;
use App\Http\Controllers\Api\V1\Staff\StaffScannerController;
use App\Http\Middleware\EnsureApiCustomer;
use App\Http\Middleware\EnsureApiStaffScanner;
use App\Http\Middleware\EnsureMobileCheckoutEnabled;
use App\Http\Middleware\OptionalApiCustomer;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| TKT House Mobile API — v1
|--------------------------------------------------------------------------
|
| Served under /api/v1. Stateless: no session, no cookies, no CSRF. Customers authenticate with a
| Sanctum personal access token (stored hashed server-side) carrying the "customer" ability.
| Staff/admin accounts can never obtain or use a token here (see EnsureApiCustomer).
|
| Phase 1 is read-mostly (sign-in, registration, token revocation). Phase 2 adds booking: /checkout/* and
| /me/orders/{n}/payment-*. Those run ONLY when MOBILE_CHECKOUT_ENABLED=true (EnsureMobileCheckoutEnabled) and only through
| the website's own checkout/payment services. Nothing here issues, cancels or changes tickets directly.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {

    // ---------------------------------------------------------------- public catalogue
    Route::middleware('throttle:120,1,api-public')->group(function () {
        Route::get('events', [EventController::class, 'index'])->name('events.index');
        Route::get('events/featured', [EventController::class, 'featured'])->name('events.featured');
        Route::get('events/locations', [EventController::class, 'locations'])->name('events.locations');
        Route::get('events/{slug}', [EventController::class, 'show'])->where('slug', '[A-Za-z0-9\-_]+')->name('events.show');
        Route::get('events/{slug}/ticket-types', [EventController::class, 'ticketTypes'])->where('slug', '[A-Za-z0-9\-_]+')->name('events.ticket-types');
    });

    // ---------------------------------------------------------------- authentication (guests)
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('login', [PasswordLoginController::class, 'store'])->middleware('throttle:10,1,api-login')->name('login');

        Route::post('otp/request', [OtpLoginController::class, 'request'])->middleware('throttle:6,1,api-otp-request')->name('otp.request');
        Route::post('otp/verify', [OtpLoginController::class, 'verify'])->middleware('throttle:10,1,api-otp-verify')->name('otp.verify');

        Route::post('register', [RegisterController::class, 'request'])->middleware('throttle:5,1,api-register')->name('register');
        Route::post('register/verify', [RegisterController::class, 'verify'])->middleware('throttle:10,1,api-register-verify')->name('register.verify');

        Route::post('password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:5,1,api-password-forgot')->name('password.forgot');
    });

    // ---------------------------------------------------------------- authenticated customer
    Route::middleware(['auth:sanctum', EnsureApiCustomer::class, 'throttle:120,1,api-customer'])->group(function () {
        Route::post('auth/logout', [TokenController::class, 'logout'])->name('auth.logout');
        Route::post('auth/logout-all', [TokenController::class, 'logoutAll'])->name('auth.logout-all');
        Route::get('auth/tokens', [TokenController::class, 'index'])->name('auth.tokens.index');
        Route::delete('auth/tokens/{tokenId}', [TokenController::class, 'destroy'])->whereNumber('tokenId')->name('auth.tokens.destroy');

        Route::get('me', [MeController::class, 'show'])->name('me.show');

        Route::get('me/orders', [OrderController::class, 'index'])->name('me.orders.index');
        Route::get('me/orders/{orderNumber}', [OrderController::class, 'show'])->where('orderNumber', '[A-Za-z0-9\-]+')->name('me.orders.show');

        Route::get('me/tickets', [TicketController::class, 'index'])->name('me.tickets.index');
        Route::get('me/tickets/{uuid}', [TicketController::class, 'show'])->whereUuid('uuid')->name('me.tickets.show');

        // Account area (same rules as the website account pages).
        Route::patch('me', [AccountController::class, 'update'])->middleware('throttle:20,1,api-me-update')->name('me.update');
        Route::post('me/email', [AccountController::class, 'requestEmailChange'])->middleware('throttle:5,1,api-me-email')->name('me.email.request');
        Route::post('me/email/confirm', [AccountController::class, 'confirmEmailChange'])->middleware('throttle:10,1,api-me-email-confirm')->name('me.email.confirm');
        Route::post('me/password', [AccountController::class, 'setPassword'])->middleware('throttle:5,1,api-me-password')->name('me.password');
        Route::post('me/deletion-request', [AccountController::class, 'requestDeletion'])->middleware('throttle:3,1,api-me-delete')->name('me.deletion-request');
        Route::get('me/deletion-request', [AccountController::class, 'deletionStatus'])->name('me.deletion-request.show');

        // Documents (token-protected; never signed/public links).
        Route::get('me/orders/{orderNumber}/invoice', [DocumentController::class, 'invoice'])->where('orderNumber', '[A-Za-z0-9\-]+')->middleware('throttle:20,1,api-docs')->name('me.orders.invoice');
        Route::get('me/tickets/{uuid}/pdf', [DocumentController::class, 'ticket'])->whereUuid('uuid')->middleware('throttle:20,1,api-docs')->name('me.tickets.pdf');

        // Push notifications.
        Route::post('me/devices', [DeviceController::class, 'store'])->middleware('throttle:20,1,api-devices')->name('me.devices.store');
        Route::delete('me/devices', [DeviceController::class, 'destroy'])->middleware('throttle:20,1,api-devices')->name('me.devices.destroy');
        Route::get('me/notification-preferences', [DeviceController::class, 'preferences'])->name('me.notification-preferences.show');
        Route::put('me/notification-preferences', [DeviceController::class, 'updatePreferences'])->middleware('throttle:20,1,api-prefs')->name('me.notification-preferences.update');
    });

    // ---------------------------------------------------------------- booking & checkout (Phase 2, feature-flagged)
    // ---- Staff scanner (off unless MOBILE_STAFF_SCANNER_ENABLED). Staff tokens carry only the "staff-scanner" ability;
    // every request re-checks the account and its scanner permission (EnsureApiStaffScanner). Admission is decided by
    // App\Services\Tickets\TicketCheckIn, the website scanner's engine.
    Route::prefix('staff')->name('staff.')->group(function () {
        Route::post('auth/login', [StaffAuthController::class, 'login'])->middleware('throttle:10,1,api-staff-login')->name('auth.login');

        Route::middleware(['auth:sanctum', EnsureApiStaffScanner::class])->group(function () {
            Route::post('auth/logout', [StaffAuthController::class, 'logout'])->name('auth.logout');
            Route::get('me', [StaffScannerController::class, 'me'])->middleware('throttle:60,1,api-staff')->name('me');
            Route::get('events/{event:id}/summary', [StaffScannerController::class, 'summary'])->whereNumber('event')->middleware('throttle:60,1,api-staff')->name('events.summary');
            // Approved two-step scanner workflow (as on the website): lookup changes nothing; check-in is an explicit staff action.
            Route::post('events/{event:id}/lookup', [StaffScannerController::class, 'lookup'])->whereNumber('event')->middleware('throttle:240,1,api-staff-scan')->name('events.lookup');
            Route::post('events/{event:id}/check-in', [StaffScannerController::class, 'checkIn'])->whereNumber('event')->middleware('throttle:240,1,api-staff-checkin')->name('events.check-in');
        });
    });

    Route::middleware(EnsureMobileCheckoutEnabled::class)->group(function () {
        // Guests and customers: pricing and the buyer/e-mail verification step.
        Route::middleware(OptionalApiCustomer::class)->group(function () {
            Route::post('checkout/quote', [CheckoutController::class, 'quote'])->middleware('throttle:40,1,api-checkout-quote')->name('checkout.quote');
            Route::post('checkout/buyer', [CheckoutController::class, 'buyer'])->middleware('throttle:10,1,api-checkout-buyer')->name('checkout.buyer');
        });

        // Verified customers only (a guest gets a token from the e-mail code first).
        Route::middleware(['auth:sanctum', EnsureApiCustomer::class])->group(function () {
            Route::get('checkout/payment-methods', [CheckoutController::class, 'paymentMethods'])->middleware('throttle:30,1,api-checkout-methods')->name('checkout.payment-methods');
            Route::post('checkout/orders', [CheckoutController::class, 'placeOrder'])->middleware('throttle:12,1,api-checkout-orders')->name('checkout.orders.store');

            Route::get('me/orders/{orderNumber}/payment-methods', [OrderPaymentController::class, 'methods'])->where('orderNumber', '[A-Za-z0-9\-]+')->middleware('throttle:30,1,api-order-pay')->name('me.orders.payment-methods');
            Route::post('me/orders/{orderNumber}/payment-session', [OrderPaymentController::class, 'session'])->where('orderNumber', '[A-Za-z0-9\-]+')->middleware('throttle:12,1,api-order-pay-session')->name('me.orders.payment-session');
            Route::get('me/orders/{orderNumber}/payment-status', [OrderPaymentController::class, 'status'])->where('orderNumber', '[A-Za-z0-9\-]+')->middleware('throttle:60,1,api-order-pay-status')->name('me.orders.payment-status');
        });
    });
});
