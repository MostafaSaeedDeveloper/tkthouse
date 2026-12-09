<?php

use App\Http\Controllers\Mobile\PaymentHandoffController;
use App\Http\Middleware\EnsureMobileCheckoutEnabled;
use Illuminate\Support\Facades\Route;

/*
| Web pages that exist only for the mobile app (loaded with the "web" middleware group from bootstrap/app.php).
| Kept out of routes/web.php so the website's routes are untouched.
*/

Route::get('/app/pay/{orderNumber}', PaymentHandoffController::class)
    ->where('orderNumber', '[A-Za-z0-9\-]+')
    ->middleware([EnsureMobileCheckoutEnabled::class, 'signed', 'throttle:30,1,mobile-handoff'])
    ->name('mobile.payment.handoff');
