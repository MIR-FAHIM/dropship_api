<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freelance marketplace: services a partner (marketer) offers to dropshippers.
 * Each service has a 16:9 mockup image, short + long description, an ad-account screenshot as proof
 * and an optional YouTube collaboration video. Hires can point at the service they were made for,
 * so each service shows its own clients served / completed jobs / rating.
 */
return new class extends Migration
{
    public function up(): void
    {
        // users.id is INT UNSIGNED on this project: index instead of a foreign key.
        Schema::create('marketer_services', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->string('skill', 40)->nullable();
            $table->string('title', 120);
            $table->string('short_description', 200);
            $table->text('description');
            $table->string('cover_image');                    // 16:9 mockup (public disk path)
            $table->string('proof_image')->nullable();        // 16:9 ad account screenshot
            $table->string('youtube_url', 255)->nullable();   // collaboration video
            $table->decimal('price_from', 12, 2)->nullable();
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | paused
            $table->timestamps();
        });

        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id')->nullable()->after('freelancer_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('freelance_hires', function (Blueprint $table) {
            $table->dropIndex(['service_id']);
            $table->dropColumn('service_id');
        });
        Schema::dropIfExists('marketer_services');
    }
};
