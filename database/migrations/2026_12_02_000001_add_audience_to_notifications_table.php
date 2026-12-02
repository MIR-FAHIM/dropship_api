<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who a notification is for: "admin" (admin alerts: new orders, recharges to verify, partner
 * applications…) or "user" (a dropshipper's/vendor's own order, payment and account updates).
 * The reseller panel shows only "user" notifications, so an admin account opening it doesn't
 * see the admin inbox there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('notifications', 'audience')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->string('audience', 20)->default('user')->index();
            });
        }

        // Existing rows: everything sent to an admin account came from the admin alerts.
        $adminIds = DB::table('users')
            ->where(function ($q) {
                $q->whereIn(DB::raw('LOWER(user_type)'), ['admin', 'superadmin'])
                    ->orWhereIn(DB::raw('LOWER(role)'), ['admin', 'superadmin']);
            })
            ->pluck('id');
        if ($adminIds->isNotEmpty()) {
            DB::table('notifications')->whereIn('send_to', $adminIds)->update(['audience' => 'admin']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notifications', 'audience')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex(['audience']);
                $table->dropColumn('audience');
            });
        }
    }
};
