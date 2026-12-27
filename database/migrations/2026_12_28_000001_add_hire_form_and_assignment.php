<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hire Experts phase 2: the full form for ad experts, the admin gives the job to an expert, separate messages, history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->json('details')->nullable()->after('brief');              // the full form (ad experts), see App\Service\HireForm
            $table->string('assign_status', 20)->nullable()->after('status')->index(); // null | price | price_refused | offered | accepted | declined
            $table->text('assign_note')->nullable()->after('assign_status');  // why the expert (or the dropshipper) said no
            $table->unsignedInteger('requested_expert_id')->nullable()->after('freelancer_id')->index(); // set when someone else got the job
            $table->json('offer')->nullable()->after('assign_note');          // other expert with another price, waiting for the dropshipper
        });

        Schema::table('freelance_hire_updates', function (Blueprint $table) {
            // dropshipper ↔ admin (and older direct jobs), or expert ↔ admin
            $table->string('thread', 20)->default('dropshipper')->after('author_role');
        });

        Schema::create('freelance_hire_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hire_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('action', 30);
            $table->json('data')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freelance_hire_logs');
        Schema::table('freelance_hire_updates', fn (Blueprint $table) => $table->dropColumn('thread'));
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->dropIndex(['assign_status']);
            $table->dropIndex(['requested_expert_id']);
            $table->dropColumn(['details', 'assign_status', 'assign_note', 'requested_expert_id', 'offer']);
        });
    }
};
