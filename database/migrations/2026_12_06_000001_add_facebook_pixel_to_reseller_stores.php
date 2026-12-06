<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook Pixel, phase 1:
 *  - a reseller saves their own Pixel ID on the store profile; their product landing pages load it.
 *  - landing page orders keep the ad click info (fbclid + UTM) so resellers see which orders came from ads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_store_profiles', function (Blueprint $table) {
            $table->string('facebook_pixel_id', 20)->nullable()->after('facebook_url');
        });

        Schema::table('landing_page_orders', function (Blueprint $table) {
            $table->string('fbclid', 500)->nullable()->after('source');
            $table->string('utm_source', 150)->nullable()->after('fbclid');
            $table->string('utm_medium', 150)->nullable()->after('utm_source');
            $table->string('utm_campaign', 150)->nullable()->after('utm_medium');
            $table->string('utm_content', 150)->nullable()->after('utm_campaign');
        });
    }

    public function down(): void
    {
        Schema::table('landing_page_orders', function (Blueprint $table) {
            $table->dropColumn(['fbclid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content']);
        });

        Schema::table('reseller_store_profiles', function (Blueprint $table) {
            $table->dropColumn('facebook_pixel_id');
        });
    }
};
