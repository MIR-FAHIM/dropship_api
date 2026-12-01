<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two admin switches on a dropshipper:
 *  - verified badge: the admin ticked this dropshipper as verified (trust mark). Separate from
 *    the automatic seller-team verification (seller_verified_at after 10 delivered orders).
 *  - advance exempt: no reliability deposit (60/130) is asked on their orders, even before
 *    5 completed orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'verified_at')) {
                $table->timestamp('verified_at')->nullable();
                $table->unsignedBigInteger('verified_by')->nullable();
            }
            if (!Schema::hasColumn('users', 'advance_exempt')) {
                $table->boolean('advance_exempt')->default(false);
                $table->timestamp('advance_exempt_at')->nullable();
                $table->unsignedBigInteger('advance_exempt_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['verified_at', 'verified_by', 'advance_exempt', 'advance_exempt_at', 'advance_exempt_by'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
