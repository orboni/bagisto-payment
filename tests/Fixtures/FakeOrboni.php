<?php

namespace Orboni\Bagisto\Tests\Fixtures;

use Illuminate\Support\Str;
use Orboni\Exception\OrboniException;
use Orboni\OrboniClient;
use Orboni\OrboniObject;

/**
 * Orboni's API in memory: the payment pages made for orders and what became
 * of them. Webhook signatures are checked by the real client.
 */
class FakeOrboni extends OrboniClient
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var list<string> "POST /checkout/sessions", in order */
    public array $calls = [];

    /** What the next calls answer with instead. */
    public ?OrboniException $failure = null;

    public function __construct()
    {
        parent::__construct('sk_test_'.str_repeat('0', 32));
    }

    public function request(string $method, string $path, ?array $params = null, array $opts = []): OrboniObject
    {
        $this->calls[] = $method.' '.$path;
        if ($this->failure) {
            throw $this->failure;
        }

        if ($method.' '.$path === 'POST /checkout/sessions') {
            $id = 'cs_test_'.Str::random(32);
            $major = number_format($params['amount'] / 100, 2, '.', '');
            $this->sessions[$id] = [
                'id' => $id,
                'object' => 'checkout.session',
                'livemode' => false,
                'url' => 'https://orboni.test/pay/'.$id,
                'status' => 'open',
                'payment_status' => 'unpaid',
                'review_reason' => null,
                'amount_total' => $params['amount'],
                'amount_due' => $major,
                'amount_received' => '0.00',
                'currency' => $params['currency'],
                'client_reference_id' => $params['client_reference_id'],
                'metadata' => $params['metadata'],
                'expires_at' => time() + 3600,
                'payment' => null,
            ];

            return $this->answer($id);
        }

        if (preg_match('~^/checkout/sessions/([^/]+)(/expire)?$~', $path, $match) !== 1 || ! isset($this->sessions[$match[1]])) {
            throw new OrboniException('No such payment.', 'invalid_request_error', httpStatus: 404);
        }
        if (isset($match[2])) {
            if ($this->sessions[$match[1]]['status'] !== 'open') {
                throw new OrboniException('The payment is not open.', 'invalid_request_error', httpStatus: 400);
            }
            $this->sessions[$match[1]]['status'] = 'expired';
        }

        return $this->answer($match[1]);
    }

    public function pay(string $id): void
    {
        $this->sessions[$id] = array_merge($this->sessions[$id], [
            'status' => 'complete',
            'payment_status' => 'paid',
            'review_reason' => null,
            'amount_received' => $this->sessions[$id]['amount_due'],
            'payment' => ['coin' => 'USDT', 'chain' => 'tron', 'amount' => $this->sessions[$id]['amount_due']],
        ]);
    }

    /** The money that paid it left the chain. */
    public function reverse(string $id): void
    {
        $this->sessions[$id] = array_merge($this->sessions[$id], [
            'status' => 'expired',
            'payment_status' => 'unpaid',
            'review_reason' => 'reversed',
            'amount_received' => '0.00',
        ]);
    }

    /** Another page of the same order, as the buyer opening it again gets one. */
    public function copy(string $id): string
    {
        $new = 'cs_test_'.Str::random(32);
        $this->sessions[$new] = ['id' => $new, 'url' => 'https://orboni.test/pay/'.$new, 'status' => 'open', 'payment_status' => 'unpaid'] + $this->sessions[$id];

        return $new;
    }

    private function answer(string $id): OrboniObject
    {
        return OrboniObject::constructFrom(json_decode((string) json_encode($this->sessions[$id])));
    }
}
