<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sourcing requests can now come from dropshippers too (not only marketers).
 * partner_id stays the requesting user's id; requester_type says which panel sent it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_product_requirements', function (Blueprint $table) {
            $table->string('requester_type', 20)->default('marketer')->after('partner_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('partner_product_requirements', function (Blueprint $table) {
            $table->dropIndex(['requester_type']);
            $table->dropColumn('requester_type');
        });
    }
};
