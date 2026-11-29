<?php

use Illuminate\Support\Facades\Route;
use Orboni\Bagisto\Http\Controllers\OrboniController;
use Webkul\Core\Http\Middleware\PreventRequestsDuringMaintenance;

// The last step of checkout, with what Bagisto's own storefront routes have:
// the buyer's currency, language and Buy Now cart come from the shop group.
Route::middleware(['web', 'shop', PreventRequestsDuringMaintenance::class])->prefix('orboni')->group(function () {
    Route::get('redirect', [OrboniController::class, 'redirect'])->name('orboni.redirect');
});

// Back from the payment page: the order's own token is the check. Open during
// maintenance too, for a payment made just before it.
Route::middleware(['web', 'shop', 'throttle:30,1'])->prefix('orboni')->group(function () {
    Route::get('return/{order}/{token}', [OrboniController::class, 'back'])
        ->whereNumber('order')->where('token', '[A-Za-z0-9]{40}')->name('orboni.return');
    Route::get('cancel/{order}/{token}', [OrboniController::class, 'cancel'])
        ->whereNumber('order')->where('token', '[A-Za-z0-9]{40}')->name('orboni.cancel');
});

// Orboni's server, not a visitor: no session, no CSRF; the signature is the check.
Route::post('orboni/webhook', [OrboniController::class, 'webhook'])->name('orboni.webhook');

Route::get('orboni/icon.svg', [OrboniController::class, 'icon'])->name('orboni.icon');
