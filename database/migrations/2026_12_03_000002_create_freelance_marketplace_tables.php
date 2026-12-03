<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freelance marketplace (phase 1: connect + monitor).
 * Verified partners (marketers + skilled people) list themselves; dropshippers send hire requests;
 * the freelancer accepts, posts progress updates, the dropshipper completes and reviews.
 * Money is paid outside ResellerBrain in phase 1 (mode = connect); phase 2 adds mode = managed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketer_profiles', function (Blueprint $table) {
            $table->string('headline', 120)->nullable()->after('user_id');
            $table->text('bio')->nullable()->after('headline');
            $table->json('skills')->nullable()->after('bio');            // ad_marketer | graphic_designer | ...
            $table->json('services')->nullable()->after('skills');       // [{title, price_from, delivery_days}]
            $table->boolean('freelance_listed')->default(false)->after('services')->index(); // partner wants to be listed
            $table->timestamp('freelance_verified_at')->nullable()->after('freelance_listed');  // admin verified badge
            $table->unsignedBigInteger('freelance_verified_by')->nullable()->after('freelance_verified_at');
        });

        Schema::create('freelance_hires', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dropshipper_id')->index();
            $table->unsignedBigInteger('freelancer_id')->index();
            $table->string('mode', 20)->default('connect');               // connect (phase 1) | managed (phase 2)
            $table->string('skill', 40);
            $table->string('title', 160);
            $table->text('brief');
            $table->string('budget_note', 160)->nullable();               // what they agreed (paid outside RB in connect mode)
            $table->string('status', 20)->default('requested')->index(); // requested | active | completed | declined | cancelled
            $table->text('decline_reason')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->string('cancelled_by', 20)->nullable();               // dropshipper | freelancer | admin
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('last_update_at')->nullable()->index();      // last progress update (for monitoring)
            $table->unsignedTinyInteger('rating')->nullable();            // 1-5, by the dropshipper
            $table->text('review')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('freelance_hire_updates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hire_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('author_role', 20);                            // freelancer | dropshipper | admin
            $table->text('body');
            $table->string('link', 500)->nullable();                     // report, drive folder, ad screenshot...
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freelance_hire_updates');
        Schema::dropIfExists('freelance_hires');
        Schema::table('marketer_profiles', function (Blueprint $table) {
            $table->dropIndex(['freelance_listed']);
            $table->dropColumn(['headline', 'bio', 'skills', 'services', 'freelance_listed', 'freelance_verified_at', 'freelance_verified_by']);
        });
    }
};
