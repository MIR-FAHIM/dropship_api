<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin → Dropshippers → Remove: a dropshipper with no money history is deleted entirely,
 * one with orders/wallet history is closed (login blocked, personal data wiped, money rows kept).
 * Every removal is logged here (the users row may be gone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'account_closed_at')) {
                $table->timestamp('account_closed_at')->nullable()->index();
                $table->unsignedBigInteger('account_closed_by')->nullable();
            }
        });

        Schema::create('dropshipper_removals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index(); // the removed dropshipper (row may be deleted)
            $table->string('mode', 10); // deleted | closed
            $table->string('name', 191)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 191)->nullable();
            $table->text('reason')->nullable();
            $table->json('summary')->nullable(); // counts of what was removed / kept
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropshipper_removals');
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'account_closed_at')) {
                $table->dropIndex(['account_closed_at']);
                $table->dropColumn(['account_closed_at', 'account_closed_by']);
            }
        });
    }
};
