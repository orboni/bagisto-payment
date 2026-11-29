<?php

namespace Orboni\Bagisto\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Orboni\Bagisto\Models\OrboniPayment;
use Orboni\Bagisto\OrderSync;
use Orboni\Bagisto\Settings;
use Orboni\Exception\OrboniException;
use Orboni\OrboniClient;
use Webkul\Sales\Contracts\Order as OrderContract;
use Webkul\Sales\Models\Order;

/**
 * Every ten minutes (Laravel's scheduler), in case a webhook was lost: reads
 * back the payment pages of orders still waiting, of orders paid but not
 * finished (something failed), and, every hour, of orders paid in the last
 * two days, whose money may still leave the chain; cancels an order whose
 * page ran out unpaid longer ago than the settings' hours. An order that
 * fails is reported and read again next time; the others are not held up by
 * it.
 */
class CheckPayments extends Command
{
    protected $signature = 'orboni:check {--limit=50 : Orders read back in one run, of those waiting, unfinished and paid each}';

    protected $description = 'Read back Orboni payments still waiting or just paid, and cancel orders left unpaid';

    /** Minutes before the same waiting or unfinished order is read back again. */
    private const RECHECK_MINUTES = 10;

    /** Minutes before the same paid order is. */
    private const RECHECK_PAID_MINUTES = 60;

    /** Hours a paid order is read back for: Orboni looks for money that left the chain for a day. */
    private const WATCH_PAID_HOURS = 48;

    private int $read = 0;

    private int $cancelled = 0;

    public function handle(OrderSync $sync): int
    {
        if (Settings::secretKey() === '') {
            $this->line('No secret key is saved; nothing to read.');

            return self::SUCCESS;
        }

        $client = Settings::client();
        // Laravel keeps the command between two runs in one process.
        $this->read = $this->cancelled = 0;

        foreach ($this->waiting() as $row) {
            $this->attempt($sync, $row, fn () => $this->checkWaiting($sync, $client, $row));
        }
        foreach ($this->unfinished()->concat($this->paid()) as $row) {
            $this->attempt($sync, $row, fn () => $this->checkPaid($sync, $client, $row));
        }

        $this->info(sprintf('Read %d, cancelled %d.', $this->read, $this->cancelled));

        return self::SUCCESS;
    }

    /** @return Collection<int, OrboniPayment> */
    private function waiting(): Collection
    {
        return $this->due(
            OrboniPayment::query()->where('finished', false)->whereNull('paid_session')->whereNotNull('session_id'),
            self::RECHECK_MINUTES,
        );
    }

    /** @return Collection<int, OrboniPayment> */
    private function unfinished(): Collection
    {
        return $this->due(OrboniPayment::query()->where('finished', false)->whereNotNull('paid_session'), self::RECHECK_MINUTES);
    }

    /** @return Collection<int, OrboniPayment> */
    private function paid(): Collection
    {
        return $this->due(
            OrboniPayment::query()->where('finished', true)->whereNotNull('paid_session')
                ->where('updated_at', '>', now()->subHours(self::WATCH_PAID_HOURS)),
            self::RECHECK_PAID_MINUTES,
        );
    }

    /**
     * Those not read for so many minutes, the longest unread first.
     *
     * @param  Builder<OrboniPayment>  $rows
     * @return Collection<int, OrboniPayment>
     */
    private function due(Builder $rows, int $minutes): Collection
    {
        return $rows
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes($minutes)))
            ->orderBy('checked_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();
    }

    private function attempt(OrderSync $sync, OrboniPayment $row, callable $check): void
    {
        $row->markChecked();

        try {
            $check();
        } catch (OrboniException $e) {
            $this->warn(sprintf('Order %d: could not read its payment: %s', $row->order_id, $e->getMessage()));
        } catch (\Throwable $e) {
            $sync->failed($row->order_id, $e);
            $this->warn(sprintf('Order %d: not finished, read again next time (the error is in the log).', $row->order_id));
        }
    }

    private function checkWaiting(OrderSync $sync, OrboniClient $client, OrboniPayment $row): void
    {
        $session = $client->checkout->sessions->retrieve((string) $row->session_id)->toArray();
        $this->read++;
        $hours = Settings::unpaidHours();

        $cancelled = $sync->locked($row->order_id, function (OrboniPayment $row, OrderContract $order) use ($sync, $session, $hours) {
            if ($order->status !== Order::STATUS_PENDING_PAYMENT && ! $row->isPaid() && ($session['payment_status'] ?? '') === 'unpaid') {
                // Cancelled or moved on in the admin: nothing left to watch.
                $row->finished = true;
                $row->save();

                return false;
            }

            $sync->apply($row, $order, $session);

            return $hours > 0 && $row->expired_unpaid_at !== null && $row->expired_unpaid_at->lt(now()->subHours($hours))
                && $sync->cancelUnpaid($row, $order, $session, trans('orboni::app.notes.cancelled-unpaid', ['hours' => $hours]));
        });
        if ($cancelled) {
            $this->cancelled++;
        }
    }

    /** Read while the order is locked, so that what it says is newer than the payment it may take back. */
    private function checkPaid(OrderSync $sync, OrboniClient $client, OrboniPayment $row): void
    {
        $sync->locked($row->order_id, function (OrboniPayment $row, OrderContract $order) use ($sync, $client) {
            if (! $row->isPaid()) {
                return;
            }

            $session = $client->checkout->sessions->retrieve((string) $row->paid_session, ['timeout' => 10, 'max_retries' => 0])->toArray();
            $this->read++;
            $sync->apply($row, $order, $session, current: true);
        });
    }
}
