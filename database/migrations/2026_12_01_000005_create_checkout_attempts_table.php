<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every click on "Continue to Checkout" in the quick order modal: who tried which product,
 * whether the form let them through (or what stopped them), and whether an order was
 * finally placed from it. Admin → Reports and Analytics → Checkout Attempts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('source', 30)->default('quick_order');
            // continued: went on to the checkout page | blocked: the form stopped them
            $table->string('outcome', 20)->index();
            $table->string('block_reason', 500)->nullable();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('product_name', 500)->nullable();
            $table->string('attribute_label', 255)->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->decimal('collection_amount', 12, 2)->nullable();
            $table->decimal('delivery_charge', 12, 2)->nullable();
            $table->decimal('estimated_profit', 12, 2)->nullable();
            $table->string('district_name', 100)->nullable();
            $table->string('thana_name', 100)->nullable();
            $table->boolean('requires_advance')->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->timestamp('ordered_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_attempts');
    }
};
