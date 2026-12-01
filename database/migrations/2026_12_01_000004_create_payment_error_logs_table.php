<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Failed wallet recharges and order advance (reliability deposit) payments: what the
 * dropshipper or admin tried, and the exact message they got. Shown on Admin → Error logs → Payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_error_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->index();
            // recharge_request | recharge_approve | recharge_reject | advance_pay | advance_approve | advance_reject | checkout_advance
            $table->string('context', 40)->index();
            $table->string('level', 20)->default('error');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->text('message');
            $table->text('errors')->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('topup_id')->nullable();
            $table->string('trx_id', 100)->nullable()->index();
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('payment_method', 50)->nullable();
            $table->string('url', 1000)->nullable();
            $table->string('method', 20)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('request_data')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_error_logs');
    }
};
