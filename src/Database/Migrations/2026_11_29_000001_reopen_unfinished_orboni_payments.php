<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Version 1.0.0 closed a payment before its order was invoiced: one whose
 * invoice or transaction failed stayed as it was for good. Opened again here,
 * the scheduled check does what is missing. Orders cancelled or closed
 * meanwhile are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orboni_payments')
            ->where('finished', true)
            ->whereNotNull('paid_session')
            ->whereIn('order_id', fn ($query) => $query->select('id')->from('orders')->whereIn('status', ['pending_payment', 'processing', 'completed']))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('order_transactions')
                ->whereColumn('order_transactions.order_id', 'orboni_payments.order_id')
                ->whereColumn('order_transactions.transaction_id', 'orboni_payments.paid_session'))
            ->update(['finished' => false, 'checked_at' => null]);
    }

    public function down(): void
    {
        // Nothing to undo: what was opened again is finished by the scheduled check.
    }
};
