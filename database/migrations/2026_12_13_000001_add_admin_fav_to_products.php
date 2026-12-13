<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product command center, phase 1: admins pin "focus products" (admin_fav).
 * Pinned products go to the top of the admin product list (newest pin first).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('admin_fav')->default(false)->index();
            $table->timestamp('admin_fav_at')->nullable();
            $table->unsignedInteger('admin_fav_by')->nullable(); // users.id is INT on this project
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['admin_fav']);
            $table->dropColumn(['admin_fav', 'admin_fav_at', 'admin_fav_by']);
        });
    }
};
