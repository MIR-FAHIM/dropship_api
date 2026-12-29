<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Potential dropshippers: what the team did with a person on the list. The score itself is not stored,
 * it is counted live from the last 14 days (PotentialDropshipperService).
 * users.id is INT on this project, so user columns are unsignedInteger without foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('potential_dropshippers')) {
            return;
        }
        Schema::create('potential_dropshippers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->unique();
            $table->string('status', 20)->default('new')->index();
            $table->text('note')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('added_at')->nullable();              // put on the list by the team, whatever the points are
            $table->timestamp('marketing_invited_at')->nullable();  // last invitation to professional marketing (Hire Experts)
            $table->timestamp('status_at')->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('potential_dropshippers');
    }
};
