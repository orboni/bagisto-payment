<?php

namespace Orboni\Bagisto;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Orboni\Bagisto\Models\OrboniPayment;
use Webkul\Sales\Contracts\Order as OrderContract;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderCommentRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Repositories\OrderTransactionRepository;

/**
 * The one place an order changes for a payment: the webhook, the buyer's
 * return and the scheduled check all bring the checkout session as Orboni
 * shows it now, so the order follows the payment whatever arrives first,
 * twice or out of order.
 *
 * - complete + paid → invoiced, which makes it Processing, with the payment
 *   recorded among the order's transactions;
 * - on its way (processing), held for the merchant's review, or partly paid
 *   → a comment; the order stays Pending Payment;
 * - expired with nothing paid → a comment; the order is cancelled after the
 *   settings' hours (the scheduled check), so a payment sent at the last
 *   minute still finds it;
 * - a paid order goes back to Pending Payment only when Orboni says money
 *   that paid it left the chain (`payment_reversed`).
 */
class OrderSync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** Webhook events remembered per order, so a retry or a replay adds nothing twice. */
    public const EVENTS_KEPT = 30;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    public const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    public function __construct(
        protected OrderRepository $orders,
        protected InvoiceRepository $invoices,
        protected OrderTransactionRepository $transactions,
        protected OrderCommentRepository $comments,
    ) {}

    /**
     * Runs `$work` with the order's row and the order read fresh, under a
     * lock on the order: the webhook and the buyer's return can land in the
     * same second. Null when the order is busy or gone.
     *
     * @template T
     *
     * @param  callable(OrboniPayment, OrderContract): T  $work
     * @return T|null
     */
    public function locked(int $orderId, callable $work): mixed
    {
        try {
            return Cache::lock('orboni.order.'.$orderId, 30)->block(5, function () use ($orderId, $work) {
                $row = OrboniPayment::query()->where('order_id', $orderId)->first();
                $order = $this->orders->find($orderId);

                return $row && $order ? $work($row, $order) : null;
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session, read back
     * @param  string  $event  the webhook's type, when a webhook brought it
     * @return bool|null true applied, false an event already taken, null the order is busy or gone
     */
    public function applyLocked(int $orderId, array $session, string $event = '', string $eventId = ''): ?bool
    {
        return $this->locked($orderId, function (OrboniPayment $row, OrderContract $order) use ($session, $event, $eventId) {
            if ($eventId !== '') {
                $events = $row->events ?? [];
                if (in_array($eventId, $events, true)) {
                    return false;
                }
                $events[] = $eventId;
                $row->events = array_slice($events, -self::EVENTS_KEPT);
                $row->save();
            }

            $this->apply($row, $order, $session, $event);

            return true;
        });
    }

    /**
     * Made for this order by this store: one of the order's own pages, its
     * id as the reference, this store's key in the metadata.
     *
     * @param  array<string, mixed>  $session
     */
    public function belongs(OrboniPayment $row, OrderContract $order, array $session): bool
    {
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];

        return $row->hasSession((string) ($session['id'] ?? ''))
            && (string) ($session['client_reference_id'] ?? '') === (string) $order->id
            && (string) ($metadata['bagisto_site'] ?? '') === Settings::siteKey()
            && $order->payment?->method === 'orboni';
    }

    /**
     * @param  array<string, mixed>  $session
     */
    public function apply(OrboniPayment $row, OrderContract $order, array $session, string $event = ''): void
    {
        $id = (string) ($session['id'] ?? '');
        if (! $this->belongs($row, $order, $session)) {
            Log::warning(sprintf('Orboni: session %s is not order %s\'s; left alone.', $id, $order->increment_id));

            return;
        }

        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        $seen = $id.':'.$status.':'.$payment;
        $paidHere = $status === 'complete' && $payment === 'paid';

        if ($row->isPaid()) {
            $this->afterPaid($row, $order, $session, $event, $paidHere, $seen);

            return;
        }

        $previous = (string) $row->state;
        if ($previous === $seen) {
            return;
        }
        $row->state = $seen;
        $row->save();

        if ($paidHere) {
            $this->complete($row, $order, $session);

            return;
        }

        switch ($payment) {
            case 'processing':
                $this->comment($order, trans('orboni::app.notes.processing'));

                return;

            case 'held':
                $this->comment($order, trans('orboni::app.notes.held', ['reason' => (string) ($session['review_reason'] ?? '—')]));

                return;

            case 'partially_paid':
                $this->comment($order, trans($status === 'expired' ? 'orboni::app.notes.partly-closed' : 'orboni::app.notes.partly', [
                    'received' => Currencies::money($session, 'amount_received'),
                    'due' => Currencies::money($session, 'amount_due'),
                ]));

                return;
        }

        // An older page of the order running out says nothing about the current one.
        if ($payment === 'unpaid' && $id === $row->session_id) {
            if ($status === 'expired') {
                $row->expired_unpaid_at ??= now();
                $row->save();
                $hours = Settings::unpaidHours();
                $this->comment($order, $hours > 0
                    ? trans('orboni::app.notes.expired', ['hours' => $hours])
                    : trans('orboni::app.notes.expired-kept'));
            } elseif ($status === 'open' && str_ends_with($previous, ':processing')) {
                $this->comment($order, trans('orboni::app.notes.dropped'));
            }
        }
    }

    /**
     * Paid in full: invoiced (Bagisto moves the order to Processing and sends
     * its invoice email), and the payment among the order's transactions.
     *
     * @param  array<string, mixed>  $session
     */
    protected function complete(OrboniPayment $row, OrderContract $order, array $session): void
    {
        $id = (string) $session['id'];
        $asked = (int) ($session['amount_total'] ?? 0);
        $askedIn = strtoupper((string) ($session['currency'] ?? ''));
        $currency = strtoupper((string) $order->order_currency_code);
        $due = Currencies::minor($order->grand_total, $currency);
        $note = $this->paidNote($session);

        if (in_array($order->status, [Order::STATUS_CANCELED, Order::STATUS_CLOSED], true)) {
            // Kept, so that what Orboni says next about this money reads as after payment.
            $row->paid_session = $id;
            $row->finished = true;
            $row->save();
            $this->comment($order, trans('orboni::app.notes.paid-after-cancel', ['payment' => $note]));
            Log::error(sprintf('Orboni: order %s was paid by session %s after it was %s.', $order->increment_id, $id, $order->status));

            return;
        }

        if ($askedIn !== $currency || $asked < $due) {
            $this->comment($order, trans('orboni::app.notes.total-changed', [
                'asked' => Currencies::format($asked, $askedIn),
                'total' => Currencies::format($due, $currency),
            ]));
            Log::error(sprintf('Orboni: order %s totals %s, but session %s asked %s; not marked paid.', $order->increment_id, Currencies::format($due, $currency), $id, Currencies::format($asked, $askedIn)));

            return;
        }

        $row->paid_session = $id;
        $row->finished = true;
        $row->save();

        $invoice = null;
        if ($order->canInvoice()) {
            $invoice = $this->invoices->create($this->invoiceData($order));
        } else {
            $this->orders->updateOrderStatus($order, Order::STATUS_PROCESSING);
        }

        $this->transactions->create([
            'transaction_id' => $id,
            'status' => 'paid',
            'type' => 'orboni',
            'payment_method' => 'orboni',
            'order_id' => $order->id,
            'invoice_id' => $invoice?->id,
            'amount' => $order->base_grand_total,
            'data' => json_encode($this->details($session)),
        ]);

        $this->comment($order, $note);
        Log::info(sprintf('Orboni: order %s paid by session %s.', $order->increment_id, $id));
    }

    /**
     * @param  array<string, mixed>  $session
     */
    protected function afterPaid(OrboniPayment $row, OrderContract $order, array $session, string $event, bool $paidHere, string $seen): void
    {
        $id = (string) $session['id'];

        if ($row->paid_session === $id) {
            if ($event === self::REVERSED && ! $paidHere) {
                // Not paid any more: the session paid in full again completes it again.
                $row->paid_session = null;
                $row->finished = false;
                $row->state = $seen;
                $row->save();
                if (! in_array($order->status, [Order::STATUS_CANCELED, Order::STATUS_CLOSED], true)) {
                    $this->orders->updateOrderStatus($order, Order::STATUS_PENDING_PAYMENT);
                }
                $this->comment($order, trans('orboni::app.notes.reversed', ['received' => Currencies::money($session, 'amount_received')]));
                Log::error(sprintf('Orboni: money that paid order %s left the chain (session %s).', $order->increment_id, $id));
            } elseif ($event === self::EXTRA) {
                $this->comment($order, trans('orboni::app.notes.extra', ['received' => Currencies::money($session, 'amount_received')]));
            }

            return;
        }

        // Another of the order's pages paid too: the buyer paid twice.
        if ($paidHere && $row->state !== $seen) {
            $row->state = $seen;
            $row->save();
            $this->comment($order, trans('orboni::app.notes.paid-twice', ['session' => $id, 'received' => Currencies::money($session, 'amount_received')]));
            Log::error(sprintf('Orboni: order %s was paid twice, again by session %s.', $order->increment_id, $id));
        }
    }

    /**
     * The buyer left the payment page without paying, or the store gave up on
     * it: cancelled when the session, as Orboni shows it now, is the order's
     * current one, closed and unpaid, and the order still waits for it.
     *
     * @param  array<string, mixed>  $session
     */
    public function cancelUnpaid(OrboniPayment $row, OrderContract $order, array $session, string $comment): bool
    {
        $unpaid = ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'unpaid';
        if (! $unpaid || ! $this->belongs($row, $order, $session) || (string) $session['id'] !== $row->session_id
            || $row->isPaid() || $order->status !== Order::STATUS_PENDING_PAYMENT || ! $order->canCancel()) {
            return false;
        }

        $row->state = $session['id'].':expired:unpaid';
        $row->finished = true;
        $row->save();

        if (! $this->orders->cancel($order)) {
            return false;
        }
        $this->comment($order, $comment);
        Log::info(sprintf('Orboni: order %s cancelled, left unpaid on %s.', $order->increment_id, $session['id']));

        return true;
    }

    /** A comment on the order for the store; the buyer is not told. */
    public function comment(OrderContract $order, string $comment): void
    {
        $this->comments->create([
            'order_id' => $order->id,
            'comment' => $comment,
            'customer_notified' => 0,
        ]);
    }

    /** Every item still to invoice, as Bagisto's own "Create invoice" does. */
    protected function invoiceData(OrderContract $order): array
    {
        $data = ['order_id' => $order->id, 'invoice' => ['items' => []]];
        foreach ($order->items as $item) {
            if ($item->qty_to_invoice > 0) {
                $data['invoice']['items'][$item->id] = $item->qty_to_invoice;
            }
        }

        return $data;
    }

    /**
     * What the transaction keeps: the session, what was paid and in what,
     * test or live.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    protected function details(array $session): array
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'provider' => 'Orboni',
            'session' => (string) $session['id'],
            'amount_received' => Currencies::money($session, 'amount_received'),
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'network' => isset($payment['chain']) ? $this->chainName((string) $payment['chain']) : null,
            'coin_amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static fn ($value) => $value !== null);
    }

    /**
     * "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…."
     *
     * @param  array<string, mixed>  $session
     */
    protected function paidNote(array $session): string
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $note = isset($payment['coin'], $payment['amount'])
            ? trans('orboni::app.notes.paid-with', [
                'amount' => (string) $payment['amount'],
                'coin' => (string) $payment['coin'],
                'network' => $this->chainName((string) ($payment['chain'] ?? '')),
                'received' => Currencies::money($session, 'amount_received'),
                'session' => (string) $session['id'],
            ])
            : trans('orboni::app.notes.paid', ['received' => Currencies::money($session, 'amount_received'), 'session' => (string) $session['id']]);

        if (empty($session['livemode'])) {
            $note .= ' '.trans('orboni::app.notes.test');
        }
        if (! empty($session['paid_late'])) {
            $note .= ' '.trans('orboni::app.notes.late');
        }

        return $note;
    }

    protected function chainName(string $chain): string
    {
        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }
}
