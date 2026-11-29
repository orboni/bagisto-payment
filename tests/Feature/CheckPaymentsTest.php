<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\Tests\OrboniTestCase;
use Webkul\Sales\Models\Order;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

beforeEach(function () {
    // The store's own orders are not this test's.
    OrboniPayment::query()->delete();
});

it('finishes an order whose webhook was lost', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $this->travel(11)->minutes();

    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.')->assertSuccessful();

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING);
});

it('finds money that left the chain when the webhook about it was lost', function () {
    [$order, $row] = $this->paidOrder();
    $this->orboni->reverse($row->session_id);
    $this->travel(61)->minutes();

    $this->artisan('orboni:check')->assertSuccessful();

    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($row->fresh()->isPaid())->toBeFalse()
        ->and($row->fresh()->finished)->toBeFalse();

    // Invoiced already, so never cancelled as left unpaid; the money back pays it again.
    $this->travel(30)->hours();
    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.');
    $this->orboni->pay($row->session_id);
    $this->travel(11)->minutes();
    $this->artisan('orboni:check');

    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($order->invoices()->count())->toBe(1);
});

it('changes nothing about an order still paid, and stops reading it after two days', function () {
    [$order, $row] = $this->paidOrder();
    $changed = $row->fresh()->updated_at;

    $this->travel(61)->minutes();
    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.');
    expect($order->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($row->fresh()->updated_at->equalTo($changed))->toBeTrue();

    $this->travel(30)->minutes();
    $this->artisan('orboni:check')->expectsOutput('Read 0, cancelled 0.');

    $this->travel(47)->hours();
    $this->artisan('orboni:check')->expectsOutput('Read 0, cancelled 0.');
});

it('reports an order it cannot finish, reads the others and comes back to it', function () {
    [$broken, $brokenRow] = $this->pendingOrder();
    [$fine, $fineRow] = $this->pendingOrder();
    $this->orboni->pay($brokenRow->session_id);
    $this->orboni->pay($fineRow->session_id);
    DB::table('orboni_payments')->where('id', $brokenRow->id)->update(['checked_at' => now()->subHour()]);

    $failing = true;
    Event::listen('sales.invoice.save.after', function ($invoice) use (&$failing, $broken) {
        if ($failing && (int) $invoice->order_id === (int) $broken->id) {
            // Not an \Exception: Bagisto leaves its transaction open after one of these.
            throw new TypeError('The invoice listener failed.');
        }
    });
    $this->travel(11)->minutes();
    $level = DB::transactionLevel();

    $this->artisan('orboni:check')
        ->expectsOutputToContain('Order '.$broken->id.': not finished')
        ->assertSuccessful();

    expect(DB::transactionLevel())->toBe($level)
        ->and($fine->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($broken->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT)
        ->and($broken->invoices()->count())->toBe(0);

    $failing = false;
    $this->travel(11)->minutes();
    $this->artisan('orboni:check');

    expect($broken->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($brokenRow->fresh()->finished)->toBeTrue();
});

it('takes back a payment it could not finish, when its money left the chain', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->pay($row->session_id);
    $failing = true;
    $this->failInvoicesWhile($failing);
    $this->webhook($row->session_id, 'checkout.session.completed')->assertStatus(503);
    expect($row->fresh()->isPaid())->toBeTrue();

    $this->orboni->reverse($row->session_id);
    $this->travel(11)->minutes();
    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.');

    expect($row->fresh()->isPaid())->toBeFalse()
        ->and($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);
});

it('finishes the orders version 1.0.0 closed before they were invoiced, once its migration ran', function () {
    [$stuck, $stuckRow] = $this->pendingOrder();
    [$fine, $fineRow] = $this->paidOrder();
    $this->orboni->pay($stuckRow->session_id);
    $stuckRow->update([
        'paid_session' => $stuckRow->session_id,
        'finished' => true,
        'state' => $stuckRow->session_id.':complete:paid',
    ]);

    (require __DIR__.'/../../src/Database/Migrations/2026_11_29_000001_reopen_unfinished_orboni_payments.php')->up();
    expect($stuckRow->fresh()->finished)->toBeFalse()
        ->and($fineRow->fresh()->finished)->toBeTrue();

    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.');

    expect($stuck->fresh()->status)->toBe(Order::STATUS_PROCESSING)
        ->and($stuck->invoices()->count())->toBe(1)
        ->and($stuck->transactions()->count())->toBe(1)
        ->and($stuckRow->fresh()->finished)->toBeTrue();
});

it('cancels an order left unpaid once the settings\' hours are over', function () {
    [$order, $row] = $this->pendingOrder();
    $this->orboni->sessions[$row->session_id]['status'] = 'expired';

    $this->travel(2)->hours();
    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 0.');
    expect($order->fresh()->status)->toBe(Order::STATUS_PENDING_PAYMENT);

    $this->travel(25)->hours();
    $this->artisan('orboni:check')->expectsOutput('Read 1, cancelled 1.');
    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELED)
        ->and($row->fresh()->finished)->toBeTrue();
});
