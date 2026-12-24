<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hire Experts: when the dropshipper would like ResellerBrain to talk with them about their request. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('freelance_hires', 'preferred_time')) {
            Schema::table('freelance_hires', function (Blueprint $table) {
                $table->string('preferred_time', 120)->nullable()->after('budget_note');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('freelance_hires', 'preferred_time')) {
            Schema::table('freelance_hires', fn (Blueprint $table) => $table->dropColumn('preferred_time'));
        }
    }
};
