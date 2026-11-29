<?php

namespace Orboni\Bagisto\Tests;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\Tests\Fixtures\FakeOrboni;
use Orboni\OrboniClient;
use Tests\TestCase;
use Webkul\Checkout\Models\Cart;
use Webkul\Customer\Models\Customer;
use Webkul\Payment\Tests\Concerns\ProvidePaymentHelpers;
use Webkul\Sales\Models\Order;

require_once __DIR__.'/Fixtures/FakeOrboni.php';

/**
 * A store with Crypto set up and Orboni's API in memory ({@see FakeOrboni}).
 * Run inside a Bagisto 2.5 store, from its folder:
 *
 *     ./vendor/bin/pest vendor/orboni/bagisto-payment/tests
 */
abstract class OrboniTestCase extends TestCase
{
    use ProvidePaymentHelpers;

    public const SECRET_KEY = 'sk_test_00000000000000000000000000000000';

    public const WEBHOOK_SECRET = 'whsec_00000000000000000000000000000000';

    public FakeOrboni $orboni;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orboni = new FakeOrboni;
        $this->app->bind(OrboniClient::class, fn () => $this->orboni);

        $this->setConfig([
            'sales.payment_methods.orboni.active' => '1',
            'sales.payment_methods.orboni.secret_key' => Crypt::encryptString(self::SECRET_KEY),
            'sales.payment_methods.orboni.webhook_secret' => Crypt::encryptString(self::WEBHOOK_SECRET),
            'sales.payment_methods.orboni.unpaid_hours' => '24',
        ]);
    }

    public function actingAsOwnerOf(Cart $cart): static
    {
        return $this->actingAs(Customer::query()->findOrFail($cart->customer_id), 'customer');
    }

    /** "Place order" with Crypto chosen. */
    public function placeOrder(Cart $cart, array $query = []): TestResponse
    {
        return $this->actingAsOwnerOf($cart)->get(route('orboni.redirect', $query));
    }

    /**
     * An order waiting for its payment, and its row.
     *
     * @return array{0: Order, 1: OrboniPayment}
     */
    public function pendingOrder(): array
    {
        $cart = $this->createCartWithItems('orboni');
        $this->placeOrder($cart)->assertRedirectContains('https://orboni.test/pay/');
        $order = $this->orderOf($cart);

        return [$order, $this->rowOf($order)];
    }

    /**
     * The same, paid.
     *
     * @return array{0: Order, 1: OrboniPayment}
     */
    public function paidOrder(): array
    {
        [$order, $row] = $this->pendingOrder();
        $this->orboni->pay($row->session_id);
        $this->webhook($row->session_id, 'checkout.session.completed')->assertOk();

        return [$order->fresh(), $row->fresh()];
    }

    public function orderOf(Cart $cart): ?Order
    {
        return Order::query()->where('cart_id', $cart->id)->latest('id')->first();
    }

    public function rowOf(Order $order): OrboniPayment
    {
        return OrboniPayment::query()->where('order_id', $order->id)->firstOrFail();
    }

    /** Orboni's event about a session, signed. The same `$event` is the same delivery again. */
    public function webhook(string $session, string $type, ?string $event = null, string $secret = self::WEBHOOK_SECRET): TestResponse
    {
        $body = (string) json_encode([
            'id' => $event ?? 'evt_test_'.Str::random(24),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $this->orboni->sessions[$session]],
        ]);
        $time = time();

        return $this->call('POST', route('orboni.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $secret),
        ], $body);
    }

    /** Invoicing fails as long as `$failing` is true, as a listener of another package would make it. */
    public function failInvoicesWhile(bool &$failing): void
    {
        Event::listen('sales.invoice.save.after', function () use (&$failing) {
            if ($failing) {
                throw new \RuntimeException('The invoice listener failed.');
            }
        });
    }
}
