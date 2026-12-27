<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The dropshipper sees their campaign products on the dashboard and answers there; notifications can open a page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_campaign_dropshippers', function (Blueprint $table) {
            $table->timestamp('seen_at')->nullable();      // first time the dashboard card was on their screen
            $table->string('answer', 20)->nullable();      // run | help | running | no
            $table->timestamp('answered_at')->nullable();
        });
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('link')->nullable();            // page inside the panel, such as /app/productdetails/12
        });
    }

    public function down(): void
    {
        Schema::table('product_campaign_dropshippers', fn (Blueprint $table) => $table->dropColumn(['seen_at', 'answer', 'answered_at']));
        Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('link'));
    }
};
