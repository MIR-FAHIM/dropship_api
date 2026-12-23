<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per "ResellerBrain connected to Claude": the sign-in code and the keys, stored only as hashes. */
return new class extends Migration
{
    public function up(): void
    {
        // A first try on the server stopped halfway and left this table empty and without its keys.
        Schema::dropIfExists('connector_grants');

        Schema::create('connector_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id'); // users.id is an unsigned int, not a bigint
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('password_mark', 64); // changes with the password: a new password disconnects
            $table->string('redirect_uri', 255);
            $table->string('code_challenge', 128);
            $table->string('code_hash', 64)->unique();
            $table->timestamp('code_expires_at')->nullable();
            $table->timestamp('code_used_at')->nullable();
            $table->string('access_hash', 64)->nullable()->unique();
            $table->timestamp('access_expires_at')->nullable();
            $table->string('refresh_hash', 64)->nullable()->unique();
            $table->string('previous_refresh_hash', 64)->nullable()->index();
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_grants');
    }
};
