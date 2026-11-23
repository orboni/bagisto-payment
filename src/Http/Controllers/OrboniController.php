<?php

namespace Orboni\Bagisto\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Orboni\Bagisto\Currencies;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\OrderSync;
use Orboni\Bagisto\PaymentPage;
use Orboni\Bagisto\Settings;
use Orboni\Exception\AmountTooSmallException;
use Orboni\Exception\ConnectionException;
use Orboni\Exception\OrboniException;
use Orboni\Exception\SignatureVerificationException;
use Symfony\Component\HttpFoundation\Response;
use Webkul\CartRule\Exceptions\CouponUsageLimitExceededException;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Repositories\CartRepository;
use Webkul\Sales\Contracts\Order as OrderContract;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;

class OrboniController extends Controller
{
    public function __construct(
        protected OrderRepository $orders,
        protected CartRepository $carts,
        protected OrderSync $sync,
        protected PaymentPage $page,
    ) {}

    /**
     * "Place order" with Crypto chosen: the order is made from the cart now,
     * Pending Payment, and the buyer goes to Orboni's payment page for it.
     * Made first, so that money arriving later always finds its order, at
     * the total and with the stock the buyer saw.
     */
    public function redirect(): RedirectResponse
    {
        if (Settings::secretKey() === '') {
            return $this->toCart(trans('orboni::app.errors.unavailable'));
        }

        $cart = Cart::getCart();
        if (! $cart) {
            return redirect()->route('shop.checkout.cart.index');
        }
        if (Cart::requiresSignInToCheckout()) {
            return redirect()->route('shop.checkout.onepage.index', request()->only('buy_now'));
        }
        if ($cart->payment?->method !== 'orboni' || Cart::hasError()) {
            return redirect()->route('shop.checkout.onepage.index', request()->only('buy_now'));
        }

        try {
            // A second press while the first is still on its way gets the same order.
            [$order, $row] = Cache::lock('orboni.cart.'.$cart->id, 30)->block(10, fn () => $this->placeOrder($cart));
        } catch (LockTimeoutException) {
            return $this->toCart(trans('orboni::app.errors.busy'));
        } catch (CouponUsageLimitExceededException) {
            Cart::removeCouponCode();
            Cart::collectTotals();

            return $this->toCheckout(trans('shop::app.checkout.coupon.usage-limit-exceeded'));
        } catch (\RuntimeException $e) {
            return $this->toCheckout($e->getMessage());
        }

        try {
            return redirect()->away($this->page->open($row, $order));
        } catch (OrboniException $e) {
            Log::error(sprintf('Orboni: order %s: no payment page (%s): %s', $order->increment_id, $e->getType(), $e->getMessage()));
            $tooSmall = $e instanceof AmountTooSmallException || ($e->getType() === 'invalid_request_error' && $e->getParam() === 'amount');

            // Nothing was asked of the buyer: the order goes and the cart comes back.
            if ((string) $row->session_id === '') {
                $this->giveBack($order, $row, trans('orboni::app.notes.no-page'));
            }

            return $this->toCheckout(trans($tooSmall ? 'orboni::app.errors.minimum' : 'orboni::app.errors.unavailable'));
        }
    }

    /**
     * @return array{0: OrderContract, 1: OrboniPayment}
     */
    protected function placeOrder(object $cart): array
    {
        if ($order = $this->orders->findOneWhere(['cart_id' => $cart->id])) {
            $row = OrboniPayment::query()->where('order_id', $order->id)->first();
            if ($row && $order->status === Order::STATUS_PENDING_PAYMENT) {
                return [$order, $row];
            }
        }

        Cart::collectTotals();
        $cart = Cart::getCart();
        if (! Currencies::supports((string) $cart->cart_currency_code)) {
            throw new \RuntimeException(trans('orboni::app.errors.currency', ['currency' => $cart->cart_currency_code]));
        }
        if (strtoupper((string) $cart->cart_currency_code) === 'USD' && Currencies::minor($cart->grand_total, 'USD') < Currencies::MIN_USD_CENTS) {
            throw new \RuntimeException(trans('orboni::app.errors.minimum'));
        }

        $order = $this->orders->create((new OrderResource($cart))->jsonSerialize());
        $this->orders->updateOrderStatus($order, Order::STATUS_PENDING_PAYMENT);
        Cart::deActivateCart();

        $row = OrboniPayment::query()->create([
            'order_id' => $order->id,
            'token' => Str::random(40),
            'sessions' => [],
            'events' => [],
        ]);

        return [$this->orders->find($order->id), $row];
    }

    /**
     * The buyer is back from the payment page: the payment is read once, so
     * the order is right even before the webhook comes (or without one).
     * Paid or on its way: Bagisto's order confirmation. Not yet: back to the
     * page while it is open.
     */
    public function back(int $order, string $token): RedirectResponse
    {
        [$row, $model] = $this->find($order, $token);
        if (! $row) {
            return redirect()->route('shop.checkout.cart.index');
        }

        $session = $this->readCurrent($row);
        if ($session !== null) {
            $this->sync->applyLocked($model->id, $session);
        }
        $row->refresh();

        if ($row->isPaid() || in_array($session['payment_status'] ?? '', ['processing', 'held', 'partially_paid'], true)) {
            return $this->toConfirmation($model);
        }
        if (($session['status'] ?? '') === 'open' && is_string($session['url'] ?? null)) {
            return redirect()->away($session['url']);
        }

        return $this->cancel($order, $token);
    }

    /**
     * The buyer left the payment page ("Cancel and go back", or "Back to the
     * store" once it ran out): the page is closed, so money that still comes
     * is held for the merchant instead of paying a cancelled order; the order
     * is cancelled and the cart comes back, to pay another way.
     */
    public function cancel(int $order, string $token): RedirectResponse
    {
        [$row, $model] = $this->find($order, $token);
        if (! $row) {
            return redirect()->route('shop.checkout.cart.index');
        }

        $session = null;
        if ((string) $row->session_id !== '' && ! $row->isPaid()) {
            try {
                $session = Settings::client()->checkout->sessions->expire((string) $row->session_id)->toArray();
            } catch (OrboniException $e) {
                Log::warning(sprintf('Orboni: order %s: could not close session %s: %s', $model->increment_id, $row->session_id, $e->getMessage()));
                $session = $this->readCurrent($row);
            }
        }

        $cancelled = $session !== null && $this->sync->locked($model->id, function (OrboniPayment $row, OrderContract $order) use ($session) {
            if ($this->sync->cancelUnpaid($row, $order, $session, trans('orboni::app.notes.cancelled-by-buyer'))) {
                return true;
            }
            $this->sync->apply($row, $order, $session);

            return false;
        });

        $model = $this->orders->find($model->id);
        if ($cancelled || $model->status === Order::STATUS_CANCELED) {
            $this->restoreCart($model);

            return $this->toCheckout(trans('orboni::app.errors.cancelled'));
        }

        return $this->toConfirmation($model);
    }

    /**
     * Orboni's events about this store's payment pages. The event is only a
     * nudge: the session is read back with the secret key before anything
     * changes. 200 for what is not ours, 401 for a bad signature, 503 to be
     * sent again.
     */
    public function webhook(Request $request): JsonResponse
    {
        $secret = Settings::webhookSecret();
        if ($secret === '' || Settings::secretKey() === '') {
            return response()->json(['result' => 'not_configured'], 503);
        }

        try {
            $event = Settings::client()->webhooks->constructEvent($request->getContent(), (string) $request->header('Webhook-Signature'), $secret)->toArray();
        } catch (SignatureVerificationException $e) {
            Log::warning('Orboni: a webhook was refused: '.$e->getMessage());

            return response()->json(['result' => 'bad_signature'], 401);
        }

        $type = (string) ($event['type'] ?? '');
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        if (! str_starts_with($type, 'checkout.session.') || preg_match(Settings::SESSION_ID, $id) !== 1
            || ! ctype_digit($reference) || (string) ($metadata['bagisto_site'] ?? '') !== Settings::siteKey()) {
            // Another store's, a payment link's, or not about a payment page.
            return response()->json(['result' => 'ignored']);
        }

        $row = OrboniPayment::query()->where('order_id', (int) $reference)->first();
        if (! $row || ! $row->hasSession($id)) {
            Log::warning(sprintf('Orboni: webhook %s for session %s: no order of this store has it.', $type, $id));

            return response()->json(['result' => 'ignored']);
        }

        try {
            $session = Settings::client()->checkout->sessions->retrieve($id)->toArray();
        } catch (ConnectionException) {
            return response()->json(['result' => 'retry_later'], 503);
        } catch (OrboniException $e) {
            Log::error(sprintf('Orboni: webhook %s: could not read session %s back: %s', $type, $id, $e->getMessage()));
            $status = $e->getHttpStatus() ?? 500;

            return response()->json(['result' => 'retry_later'], $status >= 500 || $status === 429 ? 503 : 200);
        }

        $taken = $this->sync->applyLocked($row->order_id, $session, $type, (string) ($event['id'] ?? ''));
        if ($taken === null) {
            return response()->json(['result' => 'busy'], 503);
        }

        return response()->json(['result' => $taken ? 'received' : 'duplicate']);
    }

    /** The method's icon at checkout. */
    public function icon(): Response
    {
        return response()->file(dirname(__DIR__, 2).'/Resources/images/orboni.svg', [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    /**
     * The order and its row, when the address carries the order's own token.
     *
     * @return array{0: OrboniPayment|null, 1: OrderContract|null}
     */
    protected function find(int $orderId, string $token): array
    {
        $row = OrboniPayment::query()->where('order_id', $orderId)->first();
        $order = $row ? $this->orders->find($orderId) : null;
        if (! $row || ! $order || ! hash_equals($row->token, $token)) {
            return [null, null];
        }

        return [$row, $order];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readCurrent(OrboniPayment $row): ?array
    {
        if ((string) $row->session_id === '') {
            return null;
        }

        try {
            return Settings::client()->checkout->sessions->retrieve((string) $row->session_id)->toArray();
        } catch (OrboniException $e) {
            Log::warning(sprintf('Orboni: could not read session %s: %s', $row->session_id, $e->getMessage()));

            return null;
        }
    }

    /** An order nothing was asked for yet: cancelled, and its cart active again. */
    protected function giveBack(OrderContract $order, OrboniPayment $row, string $comment): void
    {
        $row->finished = true;
        $row->save();
        if ($order->canCancel()) {
            $this->orders->cancel($order);
            $this->sync->comment($order, $comment);
        }
        $this->restoreCart($order);
    }

    /**
     * The order's cart, active again for the buyer: unless they started
     * another one meanwhile.
     */
    protected function restoreCart(OrderContract $order): void
    {
        $cart = $order->cart_id ? $this->carts->find($order->cart_id) : null;
        if (! $cart || $cart->is_active || $cart->is_buy_now) {
            return;
        }
        if ($cart->customer_id && $this->carts->findOneWhere(['customer_id' => $cart->customer_id, 'is_active' => 1])) {
            return;
        }
        if (! $cart->customer_id && Cart::getCart()) {
            return;
        }

        Cart::activateCart($cart->id);
    }

    protected function toConfirmation(OrderContract $order): RedirectResponse
    {
        session()->flash('order_id', $order->id);

        return redirect()->route('shop.checkout.onepage.success');
    }

    protected function toCheckout(string $message): RedirectResponse
    {
        session()->flash('error', $message);

        return redirect()->route(Cart::getCart() ? 'shop.checkout.onepage.index' : 'shop.checkout.cart.index');
    }

    protected function toCart(string $message): RedirectResponse
    {
        session()->flash('error', $message);

        return redirect()->route('shop.checkout.cart.index');
    }
}
