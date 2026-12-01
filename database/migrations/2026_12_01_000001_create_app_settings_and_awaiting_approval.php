<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Auto approval for new marketers, dropshippers and suppliers.
 * - app_settings: simple key/value admin settings (auto_approve_marketer, ...).
 * - users.awaiting_approval: the account registered and has never been reviewed. Only these
 *   accounts are ever auto-approved, so an account an admin deactivated stays closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('awaiting_approval')->default(false)->index();
        });

        // Partner applications still waiting for review are known for sure.
        if (Schema::hasTable('marketer_profiles')) {
            DB::table('users')
                ->where('user_type', 'marketer')
                ->where('banned', 1)
                ->whereIn('id', DB::table('marketer_profiles')->where('application_status', 'pending')->select('user_id'))
                ->update(['awaiting_approval' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['awaiting_approval']);
            $table->dropColumn('awaiting_approval');
        });
        Schema::dropIfExists('app_settings');
    }
};
