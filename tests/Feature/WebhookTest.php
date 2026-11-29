<?php

use Orboni\Bagisto\OrderSync;
use Orboni\Bagisto\Tests\OrboniTestCase;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Models\OrderTransaction;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

it('refuses an event with a wrong signature', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);

    $this->webhook($row->session_id, 'checkout.session.completed', secret: 'whsec_wrong')
        ->assertUnauthorized()
        ->assertJson(['result' => 'bad_signature']);

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
});

it('asks for the event again while no signing secret is saved', function () {
    [, $row] = $this->pendingOrder();
    $this->setConfig('sales.payment_methods.orboni.webhook_secret', '');

    $this->webhook($row->session_id, 'checkout.session.completed')
        ->assertStatus(503)
        ->assertJson(['result' => 'not_configured']);
});

it('leaves another store\'s payment alone', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $this->orboni->sessions[$row->session_id]['metadata']['bagisto_site'] = 'another';

    $this->webhook($row->session_id, 'checkout.session.completed')->assertOk()->assertJson(['result' => 'ignored']);

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
});

it('goes by the session read back, not by the event', function () {
    [$order, $row] = $this->pendingOrder();

    $this->webhook($row->session_id, 'checkout.session.completed')->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($order->invoices()->count())->toBe(0);
});

it('invoices a paid order and records the payment, once', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);

    $this->webhook($row->session_id, 'checkout.session.completed', 'evt_test_once')->assertOk()->assertJson(['result' => 'received']);
    $this->webhook($row->session_id, 'checkout.session.completed', 'evt_test_once')->assertOk()->assertJson(['result' => 'duplicate']);
    $this->webhook($row->session_id, 'checkout.session.completed')->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1)
        ->and($order->transactions()->get(['transaction_id', 'invoice_id', 'status'])->toArray())->toBe([[
            'transaction_id' => $row->session_id,
            'invoice_id' => $order->invoices()->value('id'),
            'status' => 'paid',
        ]])
        ->and($row->fresh()->paid_session)->toBe($row->session_id)
        ->and($row->fresh()->finished)->toBeTrue();
});

it('asks for the event again when invoicing fails, and finishes the order then', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $failing = true;
    $this->failInvoicesWhile($failing);

    $this->webhook($row->session_id, 'checkout.session.completed', 'evt_test_failed')->assertStatus(503);

    $after = $row->fresh();
    expect($after->isPaid())->toBeTrue()
        ->and($after->finished)->toBeFalse()
        ->and($after->state)->toBeNull()
        ->and($after->events)->toBe([])
        ->and($order->invoices()->count())->toBe(0);

    $failing = false;
    $this->webhook($row->session_id, 'checkout.session.completed', 'evt_test_failed')->assertOk()->assertJson(['result' => 'received']);

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1)
        ->and($order->transactions()->count())->toBe(1)
        ->and($row->fresh()->finished)->toBeTrue();
});

it('makes no second invoice when only the transaction failed, and takes an unfinished payment back too', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    OrderTransaction::creating(fn () => throw new RuntimeException('The transaction failed.'));

    foreach (['evt_test_first', 'evt_test_second'] as $event) {
        $this->webhook($row->session_id, 'checkout.session.completed', $event)->assertStatus(503);
    }
    expect($order->invoices()->count())->toBe(1)
        ->and($order->transactions()->count())->toBe(0)
        ->and($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($row->fresh()->finished)->toBeFalse();

    $this->orboni->reverse($row->session_id);
    $this->webhook($row->session_id, OrderSync::REVERSED)->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($row->fresh()->isPaid())->toBeFalse();
});

it('takes the payment back when its money leaves the chain, and again once it is back', function () {
    [$order, $row] = $this->paidOrder();

    $this->orboni->reverse($row->session_id);
    $this->webhook($row->session_id, OrderSync::REVERSED)->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($order->transactions()->value('status'))->toBe('reversed')
        ->and($row->fresh()->isPaid())->toBeFalse()
        ->and($row->fresh()->finished)->toBeFalse();

    $this->orboni->pay($row->session_id);
    $this->webhook($row->session_id, 'checkout.session.completed')->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1)
        ->and($order->transactions()->pluck('status')->all())->toBe(['paid']);
});

it('takes another payment after a reversal on the invoice the order has', function () {
    [$order, $row] = $this->paidOrder();
    $first = $row->session_id;
    $this->orboni->reverse($first);
    $this->webhook($first, OrderSync::REVERSED)->assertOk();

    $second = $this->orboni->copy($first);
    $row->fresh()->update(['session_id' => $second, 'sessions' => [$first, $second]]);
    $this->orboni->pay($second);
    $this->webhook($second, 'checkout.session.completed')->assertOk()->assertJson(['result' => 'received']);

    $invoice = $order->invoices()->value('id');
    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1)
        ->and($order->transactions()->orderBy('id')->get(['transaction_id', 'invoice_id', 'status'])->toArray())->toBe([
            ['transaction_id' => $first, 'invoice_id' => $invoice, 'status' => 'reversed'],
            ['transaction_id' => $second, 'invoice_id' => $invoice, 'status' => 'paid'],
        ])
        ->and($row->fresh()->paid_session)->toBe($second);
});

it('never takes a payment back for a read older than it', function () {
    [$order, $row] = $this->paidOrder();
    $this->orboni->reverse($row->session_id);

    // The buyer's return and any other event: read before the order was locked.
    $this->get(route('orboni.return', ['order' => $order->id, 'token' => $row->token]));
    $this->webhook($row->session_id, 'checkout.session.expired')->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($row->fresh()->isPaid())->toBeTrue();
});

it('marks an order paid without a transaction when it cannot be invoiced', function () {
    [$order, $row] = $this->pendingOrder();
    $order->update(['status' => Order::STATUS_FRAUD]);
    $this->orboni->pay($row->session_id);

    $this->webhook($row->session_id, 'checkout.session.completed')->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_FRAUD)
        ->and($order->transactions()->count())->toBe(0)
        ->and($row->fresh()->isPaid())->toBeTrue();
});
