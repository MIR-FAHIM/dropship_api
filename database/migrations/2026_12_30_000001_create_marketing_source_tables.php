<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Marketing channels: where new visitors come from, and which channel each new dropshipper came through.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('marketing_visits')) {
            Schema::create('marketing_visits', function (Blueprint $table) {
                $table->id();
                $table->string('visitor', 40); // random id of that browser, nothing personal
                $table->string('channel', 20);
                $table->string('campaign', 60)->default('');
                $table->string('page', 100)->nullable();
                $table->string('referrer', 100)->nullable(); // host only
                $table->date('visited_on'); // Dhaka day
                $table->timestamp('created_at')->nullable();
                $table->unique(['visitor', 'channel', 'campaign', 'visited_on'], 'marketing_visits_once_a_day');
                $table->index(['visited_on', 'channel']);
            });
        }

        if (!Schema::hasTable('user_sources')) {
            Schema::create('user_sources', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->string('channel', 20)->index(); // the one the report counts
                $table->string('link_channel', 20)->nullable(); // from the link they opened
                $table->string('heard_from', 20)->nullable(); // their own answer on the form
                $table->string('campaign', 60)->default('');
                $table->string('page', 100)->nullable();
                $table->string('referrer', 100)->nullable();
                $table->timestamp('visited_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sources');
        Schema::dropIfExists('marketing_visits');
    }
};
