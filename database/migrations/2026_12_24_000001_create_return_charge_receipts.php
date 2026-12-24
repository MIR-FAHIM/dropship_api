<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Return charges a dropshipper has given to the admin (order_return_penalties with payer = dropshipper).
 * One receipt can cover many orders; `orders` keeps what was received per order so it can be undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('return_charge_receipts')) {
            Schema::create('return_charge_receipts', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('dropshipper_id')->index(); // users.id is an unsigned INT
                $table->decimal('amount', 12, 2);
                $table->string('payment_method', 20);               // bkash | nagad | rocket | bank_transfer | cash | wallet
                $table->string('trx_id', 100)->nullable();
                $table->text('note')->nullable();
                $table->json('orders');                             // [{order_id, order_number, amount}]
                $table->string('status', 10)->default('received');  // received | undone
                $table->timestamp('received_at')->nullable()->index();
                $table->unsignedInteger('received_by')->nullable();
                $table->timestamp('undone_at')->nullable();
                $table->unsignedInteger('undone_by')->nullable();
                $table->text('undo_reason')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasColumn('order_return_penalties', 'received_amount')) {
            Schema::table('order_return_penalties', function (Blueprint $table) {
                $table->decimal('received_amount', 12, 2)->default(0)->after('amount'); // given by the dropshipper so far
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('return_charge_receipts');
        if (Schema::hasColumn('order_return_penalties', 'received_amount')) {
            Schema::table('order_return_penalties', fn (Blueprint $table) => $table->dropColumn('received_amount'));
        }
    }
};
