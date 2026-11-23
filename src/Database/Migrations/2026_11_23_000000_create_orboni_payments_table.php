<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per order paid with Orboni: its payment pages, the webhook events
 * already taken, and where the payment stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orboni_payments')) {
            return;
        }

        Schema::create('orboni_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('order_id')->unique();
            $table->string('token', 64);
            $table->string('session_id', 100)->nullable();
            $table->json('sessions')->nullable();
            $table->json('events')->nullable();
            $table->string('state', 200)->nullable();
            $table->string('paid_session', 100)->nullable();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->boolean('finished')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('expired_unpaid_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index(['finished', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orboni_payments');
    }
};
