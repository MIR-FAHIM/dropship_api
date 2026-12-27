<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hire Experts phase 3: money locked in the dropshipper's wallet, ad spend with screenshots, payments to the marketer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freelance_hire_spends', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hire_id')->index();
            $table->unsignedInteger('user_id');                 // the marketer whose card paid
            $table->decimal('usd', 10, 2);
            $table->decimal('dollar_rate', 8, 2);               // what the dropshipper gives per dollar
            $table->decimal('base_rate', 8, 2);                 // what the marketer gets per dollar
            $table->decimal('charge', 12, 2);
            $table->decimal('cost', 12, 2);
            $table->date('spent_on');
            $table->string('image');
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('pending');   // pending | approved | rejected
            $table->string('reject_reason', 300)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('freelance_hire_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hire_id')->index();
            $table->unsignedInteger('marketer_id')->index();
            $table->string('direction', 10)->default('out');    // out: to the marketer | back: the marketer gave money back
            $table->decimal('amount', 12, 2);
            $table->string('method', 30);
            $table->string('trx_id', 100)->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('voided_at')->nullable();         // a wrong entry stays visible but no longer counts
            $table->unsignedInteger('voided_by')->nullable();
            $table->timestamps();
        });

        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->decimal('locked_ads', 12, 2)->default(0);   // ad budget and service charge, two separate lines
            $table->decimal('locked_fee', 12, 2)->default(0);
            $table->decimal('charged_ads', 12, 2)->default(0);  // really deducted from the wallet at the end
            $table->decimal('charged_fee', 12, 2)->default(0);
            $table->json('money')->nullable();                  // {usd, dollar_rate, agreed_at}: what the dropshipper agreed to
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('stop_requested_at')->nullable();
            $table->string('stop_reason', 1000)->nullable();
            // Last: the wallet starts to read the columns above when this one exists.
            $table->string('money_status', 20)->nullable()->index(); // null | locked | settled
        });
    }

    public function down(): void
    {
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->dropIndex(['money_status']);
            $table->dropColumn(['locked_ads', 'locked_fee', 'charged_ads', 'charged_fee', 'money', 'settled_at', 'stop_requested_at', 'stop_reason', 'money_status']);
        });
        Schema::dropIfExists('freelance_hire_payments');
        Schema::dropIfExists('freelance_hire_spends');
    }
};
