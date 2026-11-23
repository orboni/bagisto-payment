<?php

namespace Orboni\Bagisto\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An order's Orboni payment: the order's own token (in its return and cancel
 * addresses), its payment pages (the last one current), the webhook events
 * taken, the state last applied, and the session that paid it.
 *
 * @property int $id
 * @property int $order_id
 * @property string $token
 * @property string|null $session_id
 * @property list<string>|null $sessions
 * @property list<string>|null $events
 * @property string|null $state
 * @property string|null $paid_session
 * @property int $attempt
 * @property bool $finished
 * @property Carbon|null $expires_at
 * @property Carbon|null $expired_unpaid_at
 * @property Carbon|null $checked_at
 */
class OrboniPayment extends Model
{
    protected $table = 'orboni_payments';

    protected $guarded = ['id'];

    protected $casts = [
        'sessions' => 'array',
        'events' => 'array',
        'finished' => 'boolean',
        'attempt' => 'integer',
        'expires_at' => 'datetime',
        'expired_unpaid_at' => 'datetime',
        'checked_at' => 'datetime',
    ];

    public function hasSession(string $id): bool
    {
        return $id !== '' && in_array($id, $this->sessions ?? [], true);
    }

    public function isPaid(): bool
    {
        return (string) $this->paid_session !== '';
    }
}
