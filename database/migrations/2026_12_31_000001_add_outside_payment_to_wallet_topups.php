<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A dropshipper sometimes pays ResellerBrain outside the website (cash, a direct bKash, a bank transfer).
 * An admin records it for an ad job: an approved recharge with collected_outside = 1, and hire_id = the job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_topups', function (Blueprint $table) {
            if (!Schema::hasColumn('wallet_topups', 'collected_outside')) {
                $table->boolean('collected_outside')->default(false)->after('payment_method');
            }
            if (!Schema::hasColumn('wallet_topups', 'hire_id')) {
                $table->unsignedBigInteger('hire_id')->nullable()->after('order_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('wallet_topups', function (Blueprint $table) {
            if (Schema::hasColumn('wallet_topups', 'hire_id')) {
                $table->dropIndex(['hire_id']);
                $table->dropColumn('hire_id');
            }
            if (Schema::hasColumn('wallet_topups', 'collected_outside')) {
                $table->dropColumn('collected_outside');
            }
        });
    }
};
