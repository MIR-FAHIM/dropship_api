<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nursing funnel: win back inactive dropshippers and coach them to "professional".
 *
 *  leads.inactive_reason   never_started | went_quiet (set by the daily leads:sync-inactive job)
 *  nursing_cases           one per dropshipper: stage, Take Care form answers, score /10, links, tasks
 *  nursing_events          timeline: stage moves, notes, assignment, form submitted, auto moves
 *
 * Stages: setup → review → initial_working → first_order → professional (+ paused / dropped).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            if (!Schema::hasColumn('leads', 'inactive_reason')) {
                $table->string('inactive_reason', 20)->nullable()->index();
                // When the job found them inactive; an order after this closes the lead as "reactivated".
                $table->timestamp('inactive_detected_at')->nullable();
            }
        });

        if (!Schema::hasTable('nursing_cases')) {
            Schema::create('nursing_cases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->unsignedBigInteger('lead_id')->nullable()->index();
                $table->string('stage', 20)->default('setup')->index();
                $table->string('previous_stage', 20)->nullable();
                $table->string('entered_via', 20);            // admin_tag | self_form
                $table->unsignedBigInteger('assigned_to')->nullable()->index();
                $table->json('answers')->nullable();           // Take Care form
                $table->timestamp('form_submitted_at')->nullable();
                $table->decimal('score', 3, 1)->nullable()->index();
                $table->string('score_band', 10)->nullable()->index(); // beginner | growing | ready
                $table->json('flags')->nullable();             // e.g. ["cannot_talk_to_customers"]
                $table->json('facebook_page_links')->nullable();
                $table->string('ecommerce_link', 500)->nullable();
                $table->json('tasks')->nullable();             // {key: {required: bool, done_at: ?}}
                $table->string('stage_note', 1000)->nullable(); // reason for paused / dropped / sent back
                $table->timestamp('stage_changed_at')->nullable()->index();
                $table->timestamp('first_order_at')->nullable();
                $table->timestamp('professional_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nursing_events')) {
            Schema::create('nursing_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('nursing_case_id')->index();
                $table->unsignedBigInteger('actor_id')->nullable(); // admin or the dropshipper; null = system
                $table->string('type', 30);                          // started, stage, note, assigned, form, tasks, auto
                $table->string('from_stage', 20)->nullable();
                $table->string('to_stage', 20)->nullable();
                $table->text('note')->nullable();
                $table->timestamp('created_at')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_events');
        Schema::dropIfExists('nursing_cases');
        Schema::table('leads', function (Blueprint $table) {
            if (Schema::hasColumn('leads', 'inactive_reason')) {
                $table->dropIndex(['inactive_reason']);
                $table->dropColumn(['inactive_reason', 'inactive_detected_at']);
            }
        });
    }
};
