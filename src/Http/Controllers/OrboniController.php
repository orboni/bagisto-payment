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
use Orboni\Bagisto\Exceptions\CannotPlaceOrder;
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
use Webkul\Sales\Exceptions\InsufficientInventoryException;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;
use Webkul\Shop\Http\Controllers\API\OnepageController;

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
        if (! Settings::supported() || Settings::secretKey() === '') {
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
        if ($cart->is_buy_now && ($order = $this->orderedFrom($cart)) && $order->status !== Order::STATUS_PENDING_PAYMENT) {
            // A Buy Now cart stays usable after its order, and makes one only.
            return $order->status === Order::STATUS_CANCELED ? $this->afterCancel($order) : $this->toConfirmation($order);
        }

        try {
            // A second press while the first is still on its way gets the same order.
            [$order, $row] = Cache::lock('orboni.cart.'.$cart->id, OrderSync::LOCK_SECONDS)->block(10, fn () => $this->placeOrder($cart));
        } catch (LockTimeoutException) {
            return $this->toCart(trans('orboni::app.errors.busy'));
        } catch (CouponUsageLimitExceededException) {
            Cart::removeCouponCode();
            Cart::collectTotals();

            return $this->toCheckout(trans('shop::app.checkout.coupon.usage-limit-exceeded'));
        } catch (CannotPlaceOrder|InsufficientInventoryException $e) {
            return $this->toCheckout($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $this->toCheckout(trans('orboni::app.errors.unavailable'));
        }

        if ($row->isPaid()) {
            // Paid already, even when its invoice still waits to be made.
            return $this->toConfirmation($order);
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
        // Asked for first: a store that has not run the package's migrations fails here, before it has an order.
        $row = OrboniPayment::query()
            ->whereIn('order_id', Order::query()->select('id')->where('cart_id', $cart->id)->where('status', Order::STATUS_PENDING_PAYMENT))
            ->latest('id')->first();
        if ($row) {
            return [$this->orders->find($row->order_id), $row];
        }

        Cart::collectTotals();
        $cart = Cart::getCart();
        if (! $cart) {
            throw new CannotPlaceOrder(trans('orboni::app.errors.unavailable'));
        }
        if (! Currencies::supports((string) $cart->cart_currency_code)) {
            throw new CannotPlaceOrder(trans('orboni::app.errors.currency', ['currency' => $cart->cart_currency_code]));
        }
        if (strtoupper((string) $cart->cart_currency_code) === 'USD' && Currencies::minor($cart->grand_total, 'USD') < Currencies::MIN_USD_CENTS) {
            throw new CannotPlaceOrder(trans('orboni::app.errors.minimum'));
        }
        $this->validateAsBagisto();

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
     * The checks Bagisto's own "Place order" makes: the buyer's account, the
     * minimum order, the addresses, the shipping method, and the payment
     * method still offered, which one turned off in the settings is not.
     */
    protected function validateAsBagisto(): void
    {
        try {
            app(OnepageController::class)->validateOrder();
        } catch (\Exception $e) {
            // Its own sentences for the buyer are plain exceptions; anything else is a failure.
            throw $e::class === \Exception::class ? new CannotPlaceOrder($e->getMessage(), previous: $e) : $e;
        }
    }

    /** The last order made from a cart. */
    protected function orderedFrom(object $cart): ?OrderContract
    {
        $id = Order::query()->where('cart_id', $cart->id)->max('id');

        return $id ? $this->orders->find($id) : null;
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
            try {
                $this->sync->applyLocked($model->id, $session);
            } catch (\Throwable $e) {
                // The buyer has done their part; the webhook or the scheduled check does the rest.
                $this->sync->failed($model->id, $e);
            }
        }
        $row->refresh();

        if ($row->isPaid() || in_array($session['payment_status'] ?? '', ['paid', 'processing', 'held', 'partially_paid'], true)) {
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
        if ((string) $row->session_id !== '' && ! $row->isPaid() && Settings::secretKey() !== '') {
            try {
                $session = Settings::client()->checkout->sessions->expire((string) $row->session_id)->toArray();
            } catch (OrboniException $e) {
                Log::warning(sprintf('Orboni: order %s: could not close session %s: %s', $model->increment_id, $row->session_id, $e->getMessage()));
                $session = $this->readCurrent($row);
            }
        }

        if ($session !== null) {
            try {
                $this->sync->locked($model->id, function (OrboniPayment $row, OrderContract $order) use ($session) {
                    if (! $this->sync->cancelUnpaid($row, $order, $session, trans('orboni::app.notes.cancelled-by-buyer'))) {
                        $this->sync->apply($row, $order, $session);
                    }
                });
            } catch (\Throwable $e) {
                $this->sync->failed($model->id, $e);
            }
        }

        $model = $this->orders->find($model->id);

        return $model->status === Order::STATUS_CANCELED ? $this->afterCancel($model) : $this->toConfirmation($model);
    }

    /**
     * Orboni's events about this store's payment pages. The event is only a
     * nudge: the session is read back with the secret key before anything
     * changes. 200 for what is not ours, 401 for a bad signature, 503 to be
     * sent again: Orboni could not be reached, the order is busy, or
     * something failed half way through it.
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

        try {
            $taken = $this->sync->applyLocked($row->order_id, $session, $type, (string) ($event['id'] ?? ''));
        } catch (\Throwable $e) {
            $this->sync->failed($row->order_id, $e);

            return response()->json(['result' => 'retry_later'], 503);
        }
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
        if ((string) $row->session_id === '' || Settings::secretKey() === '') {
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
        if ($order->canCancel()) {
            $this->orders->cancel($order);
            $this->sync->comment($order, $comment);
        }
        $row->finished = true;
        $row->save();
        $this->restoreCart($order);
    }

    /** A cancelled order's buyer, back at checkout with what was in it. */
    protected function afterCancel(OrderContract $order): RedirectResponse
    {
        $this->restoreCart($order);

        return $this->toCheckout(trans('orboni::app.errors.cancelled'));
    }

    /**
     * The order's cart, active again for the buyer: unless they started
     * another one meanwhile.
     */
    protected function restoreCart(OrderContract $order): void
    {
        $cart = $order->cart_id ? $this->carts->find($order->cart_id) : null;
        if (! $cart || $cart->is_active) {
            return;
        }
        if ($cart->is_buy_now) {
            $this->restoreBuyNow($order, $cart);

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

    /**
     * A Buy Now cart makes one order only, so the buyer whose cart it was
     * gets its items in a new one, as if they pressed Buy Now again (Bagisto
     * keeps them in the basket as well). The same one for every press of the
     * order's cancel link.
     */
    protected function restoreBuyNow(OrderContract $order, object $cart): void
    {
        $key = 'orboni.buy_now.'.$order->id;
        $made = (int) session($key);
        if ($made > 0) {
            if (! $this->orderedFrom((object) ['id' => $made])) {
                Cart::useBuyNowCart($made);
            }

            return;
        }
        if (! Cart::useBuyNowCart($cart->id)) {
            return;
        }

        Cart::initCart();
        $new = null;
        try {
            foreach ($cart->items as $item) {
                $data = array_merge($item->additional ?? [], ['quantity' => $item->quantity]);
                if ($new === null) {
                    $new = Cart::createBuyNowCart($item->product, $data);
                    session()->put($key, $new->id);

                    continue;
                }

                // A grouped product's others: each in the basket and in the new cart, as the first is.
                Cart::addProduct($item->product, $data);
                Cart::useBuyNowCart($new->id);
                Cart::addProduct($item->product, $data);
                Cart::initCart();
            }
        } catch (\Exception $e) {
            // Sold out or taken off sale meanwhile.
            Log::info(sprintf('Orboni: order %s: not everything bought with Buy Now could be put back: %s', $order->increment_id, $e->getMessage()));
        }

        if ($new !== null) {
            Cart::useBuyNowCart($new->id);
        }
    }

    protected function toConfirmation(OrderContract $order): RedirectResponse
    {
        session()->flash('order_id', $order->id);

        return redirect()->route('shop.checkout.onepage.success');
    }

    protected function toCheckout(string $message): RedirectResponse
    {
        session()->flash('error', $message);

        $cart = Cart::getCart();
        if (! $cart) {
            return redirect()->route('shop.checkout.cart.index');
        }

        return redirect()->route('shop.checkout.onepage.index', $cart->is_buy_now ? ['buy_now' => Cart::buyNowToken($cart->id)] : []);
    }

    protected function toCart(string $message): RedirectResponse
    {
        session()->flash('error', $message);

        return redirect()->route('shop.checkout.cart.index');
    }
}
