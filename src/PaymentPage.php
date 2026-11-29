<?php

namespace Orboni\Bagisto;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Exception\IdempotencyException;
use Orboni\Exception\OrboniException;
use Webkul\Sales\Contracts\Order as OrderContract;

/**
 * Orboni's payment page for an order: the one still open for it, or a new
 * one for the order's total in the order's currency.
 */
class PaymentPage
{
    /** A page that runs out sooner than this is not given to the buyer again. */
    public const REUSE_MIN_SECONDS = 600;

    public function __construct(protected OrderSync $sync) {}

    /**
     * The page's address, or the order's return address when its payment is
     * already in or on its way: nothing more is asked of the buyer.
     *
     * @throws OrboniException Orboni refused the page or could not be reached
     */
    public function open(OrboniPayment $row, OrderContract $order): string
    {
        $client = Settings::client();
        $currency = strtoupper((string) $order->order_currency_code);
        $amount = Currencies::minor($order->grand_total, $currency);

        if ((string) $row->session_id !== '') {
            try {
                $session = $client->checkout->sessions->retrieve((string) $row->session_id)->toArray();
                if (in_array($session['payment_status'] ?? '', ['processing', 'held', 'paid'], true)) {
                    return route('orboni.return', ['order' => $order->id, 'token' => $row->token]);
                }
                if (($session['status'] ?? '') === 'open' && is_string($session['url'] ?? null)
                    && (int) ($session['amount_total'] ?? 0) === $amount
                    && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS) {
                    return $session['url'];
                }
            } catch (OrboniException $e) {
                Log::warning(sprintf('Orboni: order %s: could not read session %s: %s', $order->increment_id, $row->session_id, $e->getMessage()));
            }
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = $row->attempt + 1;
        $body = $this->body($row, $order, $amount, $currency);

        try {
            $session = $client->checkout->sessions->create($body, ['idempotency_key' => $this->idempotencyKey($row, $order, $attempt)]);
        } catch (IdempotencyException) {
            // That lost try was sent with other details (the buyer's language):
            // Orboni refuses the key for them, and a new one is taken.
            $attempt++;
            $session = $client->checkout->sessions->create($body, ['idempotency_key' => $this->idempotencyKey($row, $order, $attempt)]);
        }
        $session = $session->toArray();

        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            throw new OrboniException('Orboni answered without a session id or address.', 'api_error');
        }

        $row->sessions = array_values(array_unique([...($row->sessions ?? []), $session['id']]));
        $row->session_id = $session['id'];
        $row->attempt = $attempt;
        $row->state = null;
        $row->finished = false;
        $row->expired_unpaid_at = null;
        $row->expires_at = (int) ($session['expires_at'] ?? 0) > 0 ? date('Y-m-d H:i:s', (int) $session['expires_at']) : now()->addHour();
        $row->checked_at = now();
        $row->save();

        $this->sync->comment($order, trans('orboni::app.notes.sent', ['session' => $session['id']]));
        Log::info(sprintf('Orboni: order %s: session %s for %s.', $order->increment_id, $session['id'], Currencies::format($amount, $currency)));

        return $session['url'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function body(OrboniPayment $row, OrderContract $order, int $amount, string $currency): array
    {
        $email = trim((string) $order->customer_email);
        $address = ['order' => $order->id, 'token' => $row->token];

        return array_filter([
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => $this->fit($this->items($order), 250),
            'details' => $this->fit(trans('orboni::app.order-at', [
                'number' => $order->increment_id,
                'store' => (string) ($order->channel_name ?: config('app.name')),
            ]), 500),
            'client_reference_id' => (string) $order->id,
            'customer_email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
            'locale' => str_replace('_', '-', app()->getLocale()),
            'success_url' => route('orboni.return', $address),
            // The buyer gave up: the order is cancelled and the cart comes back.
            'cancel_url' => route('orboni.cancel', $address),
            'metadata' => [
                'bagisto_order_id' => (string) $order->id,
                'bagisto_order_number' => (string) $order->increment_id,
                'bagisto_site' => Settings::siteKey(),
            ],
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The store, the order, its token and the try: a store restored from a
     * backup numbers its orders again, and Orboni keeps a key a day.
     */
    protected function idempotencyKey(OrboniPayment $row, OrderContract $order, int $attempt): string
    {
        return sprintf('bagisto-%s-%d-%s-%d', Settings::siteKey(), $order->id, substr($row->token, 0, 8), $attempt);
    }

    /** "Blue mug × 2, Green tea" — what the payment page shows as the purchase. */
    protected function items(OrderContract $order): string
    {
        $names = [];
        foreach ($order->items as $item) {
            if ($item->parent_id) {
                continue;
            }
            $name = trim(html_entity_decode(strip_tags((string) $item->name), ENT_QUOTES, 'UTF-8'));
            $quantity = (int) $item->qty_ordered;
            if ($name !== '' && $quantity > 0) {
                $names[] = $quantity > 1 ? $name.' × '.$quantity : $name;
            }
        }

        return implode(', ', $names);
    }

    /** At most `$max` characters, cut at a word with an ellipsis. */
    protected function fit(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return Str::limit($text, $max - 1, '…', preserveWords: true);
    }
}
