<?php

namespace Orboni\Bagisto;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Orboni\Bagisto\Models\OrboniPayment;
use Webkul\Sales\Contracts\Invoice as InvoiceContract;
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
 *   that paid it left the chain: by its event (`payment_reversed`), or, when
 *   that was lost, as the scheduled check reads the session.
 *
 * What was applied is written down last; only that the session paid the
 * order is written first (`paid_session`), and `finished` once the invoice
 * and the transaction are there. A step that fails throws, the webhook asks
 * for the event again and the scheduled check reads the payment again: each
 * does only what is still missing.
 */
class OrderSync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** The `review_reason` of a payment whose money left the chain and that is not paid any more. */
    public const REVIEW_REVERSED = 'reversed';

    /**
     * Seconds an order can be worked on alone: far longer than an invoice and
     * its email take, or a second worker would make a second invoice. Over as
     * soon as the work is, unless the worker was killed.
     */
    public const LOCK_SECONDS = 300;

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
     * same second. Null when the order is busy or gone. A database
     * transaction the work left open is undone, so that whatever comes after
     * it in the same process is kept.
     *
     * @template T
     *
     * @param  callable(OrboniPayment, OrderContract): T  $work
     * @return T|null
     */
    public function locked(int $orderId, callable $work): mixed
    {
        try {
            return Cache::lock('orboni.order.'.$orderId, self::LOCK_SECONDS)->block(5, function () use ($orderId, $work) {
                $row = OrboniPayment::query()->where('order_id', $orderId)->first();
                $order = $this->orders->find($orderId);
                $level = DB::transactionLevel();

                try {
                    return $row && $order ? $work($row, $order) : null;
                } catch (\Throwable $e) {
                    if (DB::transactionLevel() > $level) {
                        DB::rollBack($level);
                    }

                    throw $e;
                }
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
            if ($eventId !== '' && in_array($eventId, $row->events ?? [], true)) {
                return false;
            }

            $this->apply($row, $order, $session, $event);

            if ($eventId !== '') {
                $row->events = array_slice([...($row->events ?? []), $eventId], -self::EVENTS_KEPT);
                $row->save();
            }

            return true;
        });
    }

    /** What stopped an order half way, for the store's error log. */
    public function failed(int $orderId, \Throwable $e): void
    {
        report(new \RuntimeException(sprintf('Orboni: the payment of order %d could not be applied; it is tried again.', $orderId), previous: $e));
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
     * @param  bool  $current  read while the order was locked: nothing newer can have been applied since
     */
    public function apply(OrboniPayment $row, OrderContract $order, array $session, string $event = '', bool $current = false): void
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
            if ($paidHere && $row->paid_session === $id && ! $row->finished) {
                // Something failed after it was known to be paid: what is missing is done now.
                $this->complete($row, $order, $session);
                $row->state = $seen;
                $row->save();
            }
            $this->afterPaid($row, $order, $session, $event, $current, $paidHere, $seen);

            return;
        }

        if ((string) $row->state === $seen) {
            return;
        }

        if ($paidHere) {
            $this->complete($row, $order, $session);
        } else {
            $this->waiting($row, $order, $session, $status, $payment);
        }

        $row->state = $seen;
        $row->save();
    }

    /**
     * Not paid yet: a comment on where the payment stands.
     *
     * @param  array<string, mixed>  $session
     */
    protected function waiting(OrboniPayment $row, OrderContract $order, array $session, string $status, string $payment): void
    {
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
        if ($payment === 'unpaid' && (string) $session['id'] === $row->session_id) {
            // An order invoiced already is not cancelled: its money left the chain, and its comment says so.
            if ($status === 'expired' && $order->canCancel()) {
                $row->expired_unpaid_at ??= now();
                $hours = Settings::unpaidHours();
                $this->comment($order, $hours > 0
                    ? trans('orboni::app.notes.expired', ['hours' => $hours])
                    : trans('orboni::app.notes.expired-kept'));
            } elseif ($status === 'open' && str_ends_with((string) $row->state, ':processing')) {
                $this->comment($order, trans('orboni::app.notes.dropped'));
            }
        }
    }

    /**
     * Paid in full: invoiced (Bagisto moves the order to Processing and sends
     * its invoice email), and the payment among the order's transactions.
     * Done again after a failure, or once money that left the chain is back
     * or another payment takes its place, it goes by the invoice the order
     * has. The caller saves the row as finished.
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
            $this->comment($order, trans('orboni::app.notes.paid-after-cancel', ['payment' => $note]));
            Log::error(sprintf('Orboni: order %s was paid by session %s after it was %s.', $order->increment_id, $id, $order->status));
            // Kept, so that what Orboni says next about this money reads as after payment.
            $row->paid_session = $id;
            $row->finished = true;

            return;
        }

        if ($row->paid_session !== $id && ($askedIn !== $currency || $asked < $due)) {
            $this->comment($order, trans('orboni::app.notes.total-changed', [
                'asked' => Currencies::format($asked, $askedIn),
                'total' => Currencies::format($due, $currency),
            ]));
            Log::error(sprintf('Orboni: order %s totals %s, but session %s asked %s; not marked paid.', $order->increment_id, Currencies::format($due, $currency), $id, Currencies::format($asked, $askedIn)));

            return;
        }

        // From here on the order counts as paid, and is taken back if the money leaves the chain.
        $row->paid_session = $id;
        $row->finished = false;
        $row->save();

        if ($order->canInvoice()) {
            $invoice = $this->invoices->create($this->invoiceData($order));
        } else {
            $invoice = $order->invoices()->latest('id')->first();
            if ($order->status === Order::STATUS_PENDING_PAYMENT) {
                // Processing, or Completed when it was shipped before its money left the chain.
                $this->orders->updateOrderStatus($order);
            }
        }

        // A transaction belongs to an invoice; only an order that cannot have one (marked as fraud) has none.
        if ($invoice) {
            $this->record($order, $invoice, $session);
        }

        $this->comment($order, $note);
        $row->finished = true;
        Log::info(sprintf('Orboni: order %s paid by session %s.', $order->increment_id, $id));
    }

    /**
     * The payment among the order's transactions: one for each session that
     * paid it.
     *
     * @param  array<string, mixed>  $session
     */
    protected function record(OrderContract $order, InvoiceContract $invoice, array $session): void
    {
        $this->transactions->updateOrCreate([
            'order_id' => $order->id,
            'transaction_id' => (string) $session['id'],
        ], [
            'status' => 'paid',
            'type' => 'orboni',
            'payment_method' => 'orboni',
            'invoice_id' => $invoice->id,
            'amount' => $order->base_grand_total,
            'data' => json_encode($this->details($session)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $session
     */
    protected function afterPaid(OrboniPayment $row, OrderContract $order, array $session, string $event, bool $current, bool $paidHere, string $seen): void
    {
        $id = (string) $session['id'];

        if ($row->paid_session === $id) {
            // Orboni's own word that money left: its event, or a session it holds as reversed. A read
            // made before the order was locked may be older than the payment, and takes nothing back.
            $reversed = $event === self::REVERSED || ($current && ($session['review_reason'] ?? null) === self::REVIEW_REVERSED);

            if ($reversed && ! $paidHere) {
                if (! in_array($order->status, [Order::STATUS_CANCELED, Order::STATUS_CLOSED], true)) {
                    $this->orders->updateOrderStatus($order, Order::STATUS_PENDING_PAYMENT);
                }
                $order->transactions()->where('transaction_id', $id)->update(['status' => 'reversed']);
                $this->comment($order, trans('orboni::app.notes.reversed', ['received' => Currencies::money($session, 'amount_received')]));
                Log::error(sprintf('Orboni: money that paid order %s left the chain (session %s).', $order->increment_id, $id));

                // Not paid any more: the session paid in full again completes it
                // again, so it is the one read from now on.
                $row->paid_session = null;
                $row->session_id = $id;
                $row->finished = false;
                $row->state = $seen;
                $row->save();
            } elseif ($event === self::EXTRA) {
                $this->comment($order, trans('orboni::app.notes.extra', ['received' => Currencies::money($session, 'amount_received')]));
            }

            return;
        }

        // Another of the order's pages paid too: the buyer paid twice.
        if ($paidHere && $row->state !== $seen) {
            $this->comment($order, trans('orboni::app.notes.paid-twice', ['session' => $id, 'received' => Currencies::money($session, 'amount_received')]));
            Log::error(sprintf('Orboni: order %s was paid twice, again by session %s.', $order->increment_id, $id));
            $row->state = $seen;
            $row->save();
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

        if (! $this->orders->cancel($order)) {
            return false;
        }
        $this->comment($order, $comment);
        Log::info(sprintf('Orboni: order %s cancelled, left unpaid on %s.', $order->increment_id, $session['id']));

        $row->state = $session['id'].':expired:unpaid';
        $row->finished = true;
        $row->save();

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
