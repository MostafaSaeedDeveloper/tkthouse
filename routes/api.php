<?php

use App\Http\Controllers\Api\V1\Auth\OtpLoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordLoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\TokenController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Middleware\EnsureApiCustomer;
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
| Phase 1 is read-mostly: the only writes are customer sign-in / registration / token revocation.
| Nothing here places orders, opens payments, issues, cancels or changes tickets.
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
    });
});
