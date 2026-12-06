<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook Pixel, phase 2: server-side events (Meta Conversions API).
 *  - the reseller's Conversions API access token (stored encrypted).
 *  - on each landing page order: the browser info Meta needs to match the buyer, and when we
 *    sent the Purchase / Delivered events (or the last error).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_store_profiles', function (Blueprint $table) {
            $table->text('facebook_capi_token')->nullable()->after('facebook_pixel_id');
        });

        Schema::table('landing_page_orders', function (Blueprint $table) {
            $table->string('fbp', 255)->nullable()->after('utm_content');
            $table->string('fbc', 600)->nullable()->after('fbp');
            $table->string('client_ip', 45)->nullable()->after('fbc');
            $table->string('client_user_agent', 500)->nullable()->after('client_ip');
            $table->string('event_source_url', 500)->nullable()->after('client_user_agent');
            $table->timestamp('meta_purchase_sent_at')->nullable()->after('event_source_url');
            $table->timestamp('meta_delivered_sent_at')->nullable()->after('meta_purchase_sent_at');
            $table->string('meta_last_error', 500)->nullable()->after('meta_delivered_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('landing_page_orders', function (Blueprint $table) {
            $table->dropColumn([
                'fbp', 'fbc', 'client_ip', 'client_user_agent', 'event_source_url',
                'meta_purchase_sent_at', 'meta_delivered_sent_at', 'meta_last_error',
            ]);
        });

        Schema::table('reseller_store_profiles', function (Blueprint $table) {
            $table->dropColumn('facebook_capi_token');
        });
    }
};
