<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Marketers: private documents (NID), daily ad reports, payment slips, safe access with a log. Recharges: the charge of the payment method. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketer_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('type', 40);
            $table->string('file')->nullable();          // on the private disk, never a public address
            $table->string('mime', 80)->nullable();
            $table->string('value', 500)->nullable();    // a link or a Business Manager ID
            $table->string('status', 20)->default('pending')->index();
            $table->string('reason', 300)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'type']);
        });

        Schema::create('freelance_hire_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hire_id');
            $table->unsignedInteger('user_id')->index(); // the marketer
            $table->date('report_date');
            $table->json('images');
            $table->string('note', 500)->nullable();
            $table->decimal('spend_usd', 10, 2)->nullable();
            $table->unsignedInteger('reach')->nullable();
            $table->unsignedInteger('clicks')->nullable();
            $table->unsignedInteger('results')->nullable();
            $table->decimal('cost_per_result', 10, 2)->nullable();
            $table->decimal('roas', 8, 2)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->string('reject_reason', 300)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['hire_id', 'report_date']);
        });

        Schema::create('safe_access_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('admin_id')->index();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedBigInteger('api_token_id')->unique();
            $table->string('mode', 10)->default('read');  // read | full
            $table->string('ip', 45)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });

        Schema::create('safe_access_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id')->nullable()->index();
            $table->unsignedInteger('admin_id')->nullable()->index();
            $table->unsignedInteger('user_id')->index();
            $table->string('action', 80);
            $table->unsignedBigInteger('hire_id')->nullable();
            $table->json('data')->nullable();
            $table->timestamps();
        });

        Schema::table('freelance_hire_payments', fn (Blueprint $table) => $table->string('slip')->nullable());
        Schema::table('settlement_invoices', fn (Blueprint $table) => $table->string('slip')->nullable());
        Schema::table('marketer_profiles', fn (Blueprint $table) => $table->boolean('mask_identity')->default(true));
        Schema::table('wallet_topups', function (Blueprint $table) {
            $table->decimal('charge', 12, 2)->default(0);   // paid on top of the amount, never goes into the wallet
            $table->string('charge_rule', 40)->nullable();  // "2%" or "৳20", as it was on that day
        });
    }

    public function down(): void
    {
        Schema::table('wallet_topups', fn (Blueprint $table) => $table->dropColumn(['charge', 'charge_rule']));
        Schema::table('marketer_profiles', fn (Blueprint $table) => $table->dropColumn('mask_identity'));
        Schema::table('settlement_invoices', fn (Blueprint $table) => $table->dropColumn('slip'));
        Schema::table('freelance_hire_payments', fn (Blueprint $table) => $table->dropColumn('slip'));
        Schema::dropIfExists('safe_access_logs');
        Schema::dropIfExists('safe_access_sessions');
        Schema::dropIfExists('freelance_hire_reports');
        Schema::dropIfExists('marketer_documents');
    }
};
