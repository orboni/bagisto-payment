<?php

use Illuminate\Support\Facades\Event;
use Orboni\Bagisto\Tests\OrboniTestCase;
use Orboni\Exception\OrboniException;
use Webkul\Checkout\Facades\Cart;
use Webkul\Core\Models\Currency;
use Webkul\Core\Models\CurrencyExchangeRate;
use Webkul\Sales\Models\Order;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

it('makes the order as pending payment and sends the buyer to its payment page', function () {
    $cart = $this->createCartWithItems('orboni');

    $response = $this->placeOrder($cart);

    $order = $this->orderOf($cart);
    $row = $this->rowOf($order);
    $session = $this->orboni->sessions[$row->session_id];

    $response->assertRedirect($session['url']);
    expect($order->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($cart->fresh()->is_active)->toBeFalsy()
        ->and($session['amount_total'])->toBe((int) round($order->grand_total * 100))
        ->and($session['client_reference_id'])->toBe((string) $order->id);
});

it('makes the order in the currency the buyer shops in', function () {
    $euro = Currency::query()->where('code', 'EUR')->first() ?? Currency::factory()->create(['code' => 'EUR', 'name' => 'Euro']);
    CurrencyExchangeRate::query()->updateOrCreate(['target_currency' => $euro->id], ['rate' => 0.5]);
    core()->getDefaultChannel()->currencies()->syncWithoutDetaching([$euro->id]);

    $cart = $this->createCartWithItems('orboni');

    $this->withSession(['currency' => 'EUR'])->placeOrder($cart)->assertRedirectContains('https://orboni.test/pay/');

    $order = $this->orderOf($cart);
    $session = $this->orboni->sessions[$this->rowOf($order)->session_id];

    expect($order->order_currency_code)->toBe('EUR')
        ->and(round((float) $order->grand_total, 2))->toBe(round($order->base_grand_total * 0.5, 2))
        ->and($session['currency'])->toBe('eur')
        ->and($session['amount_total'])->toBe((int) round($order->grand_total * 100));
});

it('makes no order while the method is turned off', function () {
    $cart = $this->createCartWithItems('orboni');
    $this->setConfig('sales.payment_methods.orboni.active', '0');

    $this->placeOrder($cart)
        ->assertRedirect(route('shop.checkout.onepage.index'))
        ->assertSessionHas('error', trans('shop::app.checkout.cart.specify-payment-method'));

    expect($this->orderOf($cart))->toBeNull()
        ->and($this->orboni->calls)->toBe([])
        ->and($cart->fresh()->is_active)->toBeTruthy();
});

it('makes no order that Bagisto itself would refuse', function () {
    $cart = $this->createCartWithItems('orboni', ['shipping_method' => null]);

    $this->placeOrder($cart)
        ->assertRedirect(route('shop.checkout.onepage.index'))
        ->assertSessionHas('error', trans('shop::app.checkout.cart.specify-shipping-method'));

    expect($this->orderOf($cart))->toBeNull()
        ->and($this->orboni->calls)->toBe([]);
});

it('gives the same order and page when pressed twice, after a cancelled one too', function () {
    $cart = $this->createCartWithItems('orboni');
    $this->placeOrder($cart);
    $first = $this->orderOf($cart);
    $this->get(route('orboni.cancel', ['order' => $first->id, 'token' => $this->rowOf($first)->token]));
    expect($first->fresh()->status)->toBe(Order::STATUS_CANCELED);

    $again = $this->placeOrder($cart);
    $second = $this->orderOf($cart);
    expect($second->id)->not->toBe($first->id);

    // The second press had read the cart before the first one closed it.
    Cart::activateCart($cart->id);
    $this->placeOrder($cart)->assertRedirect($again->headers->get('Location'));

    expect(Order::query()->where('cart_id', $cart->id)->count())->toBe(2);
});

it('cancels the order and gives the cart back when Orboni gives no page', function () {
    $cart = $this->createCartWithItems('orboni');
    $this->orboni->failure = new OrboniException('Down for a moment.', 'api_error', httpStatus: 500);

    $this->placeOrder($cart)
        ->assertRedirect(route('shop.checkout.onepage.index'))
        ->assertSessionHas('error', trans('orboni::app.errors.unavailable'));

    expect($this->orderOf($cart)->status)->toBe(Order::STATUS_CANCELED)
        ->and($cart->fresh()->is_active)->toBeTruthy();
});

it('never shows the buyer an internal error', function () {
    $cart = $this->createCartWithItems('orboni');
    Event::listen('checkout.order.save.before', fn () => throw new RuntimeException('SQLSTATE[HY000]: insert into `orders`'));

    $this->placeOrder($cart)->assertSessionHas('error', trans('orboni::app.errors.unavailable'));

    expect($this->orderOf($cart))->toBeNull()
        ->and($this->orboni->calls)->toBe([]);
});

it('never asks for a payment that is already in', function (bool $known) {
    $cart = $this->createCartWithItems('orboni', ['is_active' => 0, 'is_buy_now' => 1]);
    $query = ['buy_now' => Cart::buyNowToken($cart->id)];
    $this->placeOrder($cart, $query);
    $order = $this->orderOf($cart);
    $row = $this->rowOf($order);
    $this->orboni->pay($row->session_id);

    if ($known) {
        // Its webhook came, and its invoice failed.
        $failing = true;
        $this->failInvoicesWhile($failing);
        $this->webhook($row->session_id, 'checkout.session.completed')->assertStatus(503);
    }

    $this->placeOrder($cart, $query)->assertRedirect($known
        ? route('shop.checkout.onepage.success')
        : route('orboni.return', ['order' => $order->id, 'token' => $row->token]));

    expect($this->orboni->sessions)->toHaveCount(1);
})->with(['its webhook came' => true, 'its webhook did not come yet' => false]);

it('makes one order only from a Buy Now cart', function () {
    $cart = $this->createCartWithItems('orboni', ['is_active' => 0, 'is_buy_now' => 1]);
    $query = ['buy_now' => Cart::buyNowToken($cart->id)];

    $this->placeOrder($cart, $query);
    $order = $this->orderOf($cart);
    $session = $this->rowOf($order)->session_id;
    $this->orboni->pay($session);
    $this->webhook($session, 'checkout.session.completed')->assertOk();

    $this->placeOrder($cart, $query)->assertRedirect(route('shop.checkout.onepage.success'));

    expect(Order::query()->where('cart_id', $cart->id)->count())->toBe(1);
});
