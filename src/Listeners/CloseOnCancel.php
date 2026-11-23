<?php

namespace Orboni\Bagisto\Listeners;

use Illuminate\Support\Facades\Log;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\Settings;
use Orboni\Exception\OrboniException;

/**
 * An order cancelled in the admin: its payment page is closed, so money that
 * still comes to it is held for the merchant's review instead of paying a
 * cancelled order.
 */
class CloseOnCancel
{
    public function handle(mixed $order): void
    {
        if (! is_object($order) || ($order->payment?->method ?? null) !== 'orboni' || Settings::secretKey() === '') {
            return;
        }

        $row = OrboniPayment::query()->where('order_id', $order->id)->first();
        if (! $row || (string) $row->session_id === '' || $row->isPaid()) {
            return;
        }

        try {
            Settings::client()->checkout->sessions->expire((string) $row->session_id);
        } catch (OrboniException $e) {
            Log::warning(sprintf('Orboni: order %s was cancelled, but its session %s was not closed: %s', $order->increment_id, $row->session_id, $e->getMessage()));
        }
        $row->finished = true;
        $row->save();
    }
}
