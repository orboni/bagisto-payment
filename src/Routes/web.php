<?php

use Illuminate\Support\Facades\Route;
use Orboni\Bagisto\Http\Controllers\OrboniController;

// The buyer's side: in the web group, with the cart and the session.
Route::middleware(['web', 'cart.buy_now'])->prefix('orboni')->group(function () {
    Route::get('redirect', [OrboniController::class, 'redirect'])->name('orboni.redirect');
});

// Back from the payment page: the order's own token is the check.
Route::middleware(['web', 'throttle:30,1'])->prefix('orboni')->group(function () {
    Route::get('return/{order}/{token}', [OrboniController::class, 'back'])
        ->whereNumber('order')->where('token', '[A-Za-z0-9]{40}')->name('orboni.return');
    Route::get('cancel/{order}/{token}', [OrboniController::class, 'cancel'])
        ->whereNumber('order')->where('token', '[A-Za-z0-9]{40}')->name('orboni.cancel');
});

// Orboni's server, not a visitor: no session, no CSRF; the signature is the check.
Route::post('orboni/webhook', [OrboniController::class, 'webhook'])->name('orboni.webhook');

Route::get('orboni/icon.svg', [OrboniController::class, 'icon'])->name('orboni.icon');
