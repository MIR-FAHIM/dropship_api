<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Light activity log for the admin activity report. Only events that have no
 * table of their own land here (daily app use, "contact us" clicks); orders,
 * logins, carts etc. are counted from their own tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('activity_logs')) {
            return;
        }

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            // Production users.id is INT UNSIGNED: no foreign key.
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('user_type', 30)->nullable();
            $table->string('action', 50);
            $table->string('subject', 100)->nullable();
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
