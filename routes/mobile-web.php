<?php

use App\Http\Controllers\Account\AccountDeletionPageController;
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

/*
| Public account-deletion page (Google Play requires a web link where users can ask for their account and data to be
| deleted without the app). Not behind any feature flag: it only records a request for staff to process.
*/
Route::get('/account/delete', [AccountDeletionPageController::class, 'show'])->name('account.deletion.show');
Route::post('/account/delete', [AccountDeletionPageController::class, 'send'])
    ->middleware('throttle:10,1,account-deletion-send')->name('account.deletion.send');
Route::post('/account/delete/confirm', [AccountDeletionPageController::class, 'confirm'])
    ->middleware('throttle:20,1,account-deletion-confirm')->name('account.deletion.confirm');
Route::post('/account/delete/restart', [AccountDeletionPageController::class, 'restart'])->name('account.deletion.restart');
