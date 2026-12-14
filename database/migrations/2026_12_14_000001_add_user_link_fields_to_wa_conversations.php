<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp CRM: an admin can link a chat to a ResellerBrain account by hand (or unlink a wrong match).
 * user_link_locked = true stops the automatic phone match from changing it on the next message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->boolean('user_link_locked')->default(false)->after('user_id');
            $table->unsignedInteger('user_linked_by')->nullable()->after('user_link_locked'); // users.id is INT
            $table->timestamp('user_linked_at')->nullable()->after('user_linked_by');
        });
    }

    public function down(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropColumn(['user_link_locked', 'user_linked_by', 'user_linked_at']);
        });
    }
};
