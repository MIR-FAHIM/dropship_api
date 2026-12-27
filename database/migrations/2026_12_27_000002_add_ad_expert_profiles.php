<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hire Experts → ad experts: what a dropshipper sees about an ad marketer (first name, experience, platforms, charge,
 * dollar rate) and the screenshots that prove it, each checked by an admin.
 * Base rate and ResellerBrain's markup are kept apart; a hire keeps the rates it was asked with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketer_profiles', function (Blueprint $table) {
            $table->string('display_name', 20)->nullable();                    // the only name a dropshipper sees
            $table->unsignedTinyInteger('experience_years')->nullable();
            $table->json('platforms')->nullable();                             // facebook | google | tiktok | youtube
            $table->json('tracking')->nullable();                              // pixel | capi | server_side
            $table->json('capabilities')->nullable();                          // product_angle | creative_strategy | ...
            $table->string('fee_model', 10)->nullable();                       // flat | slab
            $table->decimal('fee_flat', 12, 2)->nullable();                    // ৳, before markup
            $table->json('fee_slabs')->nullable();                             // [{up_to_usd: number|null, fee: ৳}]
            $table->decimal('base_dollar_rate', 8, 2)->nullable();             // ৳ per $, before markup
            $table->decimal('dollar_markup', 8, 2)->nullable();                // null = the general markup
            $table->decimal('fee_markup_percent', 5, 2)->nullable();           // null = the general markup
            $table->decimal('min_daily_budget_usd', 8, 2)->nullable();
            $table->unsignedSmallInteger('launch_hours_min')->nullable();
            $table->unsignedSmallInteger('launch_hours_max')->nullable();
            $table->string('scaling_note', 500)->nullable();
            $table->decimal('verified_spend_usd', 14, 2)->nullable();          // set by an admin after checking the proofs
        });

        // users.id is INT UNSIGNED on this project: index instead of a foreign key.
        Schema::create('marketer_proofs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->string('kind', 10);                                        // spend | result | running
            $table->unsignedTinyInteger('account_no')->nullable();             // spend: ad account 1, 2, 3...
            $table->string('image');
            $table->string('niche', 40)->nullable();
            $table->string('campaign_type', 20)->nullable();                   // purchase | message
            $table->json('metrics')->nullable();                               // {spend_usd, roas, cpa, ctr, results}
            $table->string('caption', 120)->nullable();
            $table->string('status', 10)->default('pending')->index();         // pending | approved | rejected
            $table->string('reject_reason', 300)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('marketer_services', function (Blueprint $table) {
            // Services that are live today stay live; new or changed pictures wait for an admin.
            $table->string('images_status', 10)->default('approved')->index(); // approved | pending | rejected
            $table->string('images_reject_reason', 300)->nullable();
        });

        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->json('quote')->nullable();                                 // rates on the day of the request
        });
    }

    public function down(): void
    {
        Schema::table('freelance_hires', fn (Blueprint $table) => $table->dropColumn('quote'));
        Schema::table('marketer_services', function (Blueprint $table) {
            $table->dropIndex(['images_status']);
            $table->dropColumn(['images_status', 'images_reject_reason']);
        });
        Schema::dropIfExists('marketer_proofs');
        Schema::table('marketer_profiles', fn (Blueprint $table) => $table->dropColumn(['display_name', 'experience_years', 'platforms', 'tracking',
            'capabilities', 'fee_model', 'fee_flat', 'fee_slabs', 'base_dollar_rate', 'dollar_markup', 'fee_markup_percent',
            'min_daily_budget_usd', 'launch_hours_min', 'launch_hours_max', 'scaling_note', 'verified_spend_usd']));
    }
};
