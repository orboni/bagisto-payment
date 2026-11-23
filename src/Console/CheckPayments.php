<?php

namespace Orboni\Bagisto\Console;

use Illuminate\Console\Command;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\OrderSync;
use Orboni\Bagisto\Settings;
use Orboni\Exception\OrboniException;
use Webkul\Sales\Contracts\Order as OrderContract;
use Webkul\Sales\Models\Order;

/**
 * Every ten minutes (Laravel's scheduler): reads back the payment pages of
 * orders still waiting, in case a webhook was lost, and cancels an order
 * whose page ran out unpaid longer ago than the settings' hours.
 */
class CheckPayments extends Command
{
    protected $signature = 'orboni:check {--limit=50 : Orders read back in one run}';

    protected $description = 'Read back Orboni payments still waiting and cancel orders left unpaid';

    /** Minutes before the same order is read back again. */
    private const RECHECK_MINUTES = 10;

    public function handle(OrderSync $sync): int
    {
        if (Settings::secretKey() === '') {
            $this->line('No secret key is saved; nothing to read.');

            return self::SUCCESS;
        }

        $client = Settings::client();
        $hours = Settings::unpaidHours();
        $read = $cancelled = 0;

        $rows = OrboniPayment::query()
            ->where('finished', false)
            ->whereNotNull('session_id')
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(self::RECHECK_MINUTES)))
            ->orderBy('checked_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        foreach ($rows as $row) {
            $row->checked_at = now();
            $row->save();

            try {
                $session = $client->checkout->sessions->retrieve((string) $row->session_id)->toArray();
            } catch (OrboniException $e) {
                $this->warn(sprintf('Order %d: could not read %s: %s', $row->order_id, $row->session_id, $e->getMessage()));

                continue;
            }
            $read++;

            $done = $sync->locked($row->order_id, function (OrboniPayment $row, OrderContract $order) use ($sync, $session, $hours) {
                if ($order->status !== Order::STATUS_PENDING_PAYMENT && ! $row->isPaid() && ($session['payment_status'] ?? '') === 'unpaid') {
                    // Cancelled or moved on in the admin: nothing left to watch.
                    $row->finished = true;
                    $row->save();

                    return false;
                }

                $sync->apply($row, $order, $session);
                $row->refresh();

                return $hours > 0 && $row->expired_unpaid_at !== null && $row->expired_unpaid_at->lt(now()->subHours($hours))
                    && $sync->cancelUnpaid($row, $order, $session, trans('orboni::app.notes.cancelled-unpaid', ['hours' => $hours]));
            });
            if ($done) {
                $cancelled++;
            }
        }

        $this->info(sprintf('Read %d, cancelled %d.', $read, $cancelled));

        return self::SUCCESS;
    }
}
