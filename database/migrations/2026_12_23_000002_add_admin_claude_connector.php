<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Claude for admins: who may connect (with their authenticator secret), and a log of every use. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('connector_grants', 'audience')) {
            // Which address the keys belong to: a dropshipper key never opens the admin address, and the reverse.
            Schema::table('connector_grants', fn (Blueprint $table) => $table->string('audience', 20)->default('dropshipper')->after('user_id'));
        }

        // Dropped first so a half-finished run can simply be repeated.
        Schema::dropIfExists('connector_admin_logs');
        Schema::dropIfExists('connector_admins');

        Schema::create('connector_admins', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->unique(); // users.id is an unsigned int, not a bigint
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->text('totp_secret'); // encrypted with APP_KEY
            $table->unsignedBigInteger('totp_last_step')->nullable(); // a code works once
            $table->timestamps();
        });

        Schema::create('connector_admin_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->string('event', 60);
            $table->string('detail', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_admin_logs');
        Schema::dropIfExists('connector_admins');
        Schema::table('connector_grants', fn (Blueprint $table) => $table->dropColumn('audience'));
    }
};
