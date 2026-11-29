<?php

use Orboni\Bagisto\Tests\OrboniTestCase;
use Webkul\Checkout\Facades\Cart as CartFacade;
use Webkul\Checkout\Models\Cart;
use Webkul\Sales\Models\Order;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

it('brings a buyer who paid to the confirmation, with the order paid', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);

    $this->get(route('orboni.return', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect(route('shop.checkout.onepage.success'))
        ->assertSessionHas('order_id', $order->id);

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1);
});

it('sends a buyer who has not paid back to the open page', function () {
    [$order, $row] = $this->pendingOrder();

    $this->get(route('orboni.return', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect($this->orboni->sessions[$row->session_id]['url']);

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
});

it('shows the confirmation, not an error page, when the paid order cannot be finished yet', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $failing = true;
    $this->failInvoicesWhile($failing);

    $this->get(route('orboni.return', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect(route('shop.checkout.onepage.success'));

    expect($row->fresh()->finished)->toBeFalse()
        ->and($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
});

it('shows the confirmation when the secret key is gone', function () {
    [$order, $row] = $this->pendingOrder();
    $this->setConfig('sales.payment_methods.orboni.secret_key', 'encrypted with a key the store no longer has');

    $this->get(route('orboni.return', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect(route('shop.checkout.onepage.success'));
});

it('does nothing without the order\'s own token', function (string $route) {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $calls = count($this->orboni->calls);

    $this->get(route($route, ['order' => $order->id, 'token' => str_repeat('x', 40)]))
        ->assertRedirect(route('shop.checkout.cart.index'));

    expect($this->orboni->calls)->toHaveCount($calls)
        ->and($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
})->with(['orboni.return', 'orboni.cancel']);

it('cancels the order, closes its page and gives the cart back', function () {
    [$order, $row] = $this->pendingOrder();

    $this->get(route('orboni.cancel', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect(route('shop.checkout.onepage.index'))
        ->assertSessionHas('error', trans('orboni::app.errors.cancelled'));

    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELED)
        ->and($this->orboni->sessions[$row->session_id]['status'])->toBe('expired')
        ->and($row->fresh()->finished)->toBeTrue()
        ->and(Cart::query()->find($order->cart_id)->is_active)->toBeTruthy();
});

it('does not cancel an order that was paid', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);

    $this->get(route('orboni.cancel', ['order' => $order->id, 'token' => $row->token]))
        ->assertRedirect(route('shop.checkout.onepage.success'));

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING);
});

it('gives the items of a cancelled Buy Now purchase back, once', function () {
    $cart = $this->createCartWithItems('orboni', ['is_active' => 0, 'is_buy_now' => 1]);
    $this->placeOrder($cart, ['buy_now' => CartFacade::buyNowToken($cart->id)]);
    $order = $this->orderOf($cart);
    $cancel = route('orboni.cancel', ['order' => $order->id, 'token' => $this->rowOf($order)->token]);
    $made = fn () => Cart::query()->where('is_buy_now', 1)->where('customer_id', $cart->customer_id)->where('id', '>', $cart->id)->get();

    $response = $this->get($cancel);

    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELED)
        ->and($made())->toHaveCount(1);
    $new = $made()->first();
    expect($new->items->pluck('product_id')->all())->toBe($cart->items->pluck('product_id')->all())
        ->and((int) $new->items->first()->quantity)->toBe((int) $cart->items->first()->quantity);

    parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
    expect(CartFacade::parseBuyNowToken($query['buy_now'] ?? null))->toBe($new->id);

    $this->get($cancel);
    expect($made())->toHaveCount(1);
});
