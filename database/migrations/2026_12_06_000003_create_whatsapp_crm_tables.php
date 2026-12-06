<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp CRM (admin panel), phase 1: one conversation per contact phone, its messages
 * (from the contact, from the CRM, and from the WhatsApp Business app on the phone via
 * coexistence echoes) and internal admin notes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A first run on MySQL stopped after creating an empty wa_conversations (users.id is INT,
        // the old foreign key wanted BIGINT). Clear such empty leftovers so this can run again.
        foreach (['wa_conversation_notes', 'wa_messages', 'wa_conversations'] as $leftover) {
            if (Schema::hasTable($leftover) && DB::table($leftover)->count() === 0) {
                Schema::drop($leftover);
            }
        }

        // users.id is INT UNSIGNED (increments) on this project, so user columns match it and
        // carry an index instead of a foreign key (same as partner_stores.user_id).
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 32)->unique();               // E.164 digits, no '+'
            $table->string('profile_name')->nullable();           // WhatsApp profile / saved contact name
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('contact_type', 20)->default('unknown')->index(); // reseller|marketer|supplier|team|unknown
            $table->string('status', 20)->default('open')->index();          // open|closed
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_message_preview', 255)->nullable();
            $table->string('last_direction', 10)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('last_inbound_at')->nullable();     // starts WhatsApp's 24-hour reply window
            $table->timestamps();
        });

        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
            $table->string('wamid', 191)->nullable()->unique();
            $table->string('direction', 10);                      // in|out
            $table->string('source', 20)->default('contact');     // contact|crm|phone_app|history
            $table->string('type', 30)->default('text');          // text|image|document|audio|video|sticker|location|...
            $table->text('body')->nullable();                      // text or caption
            $table->string('media_id', 191)->nullable();
            $table->string('media_mime', 120)->nullable();
            $table->string('media_filename')->nullable();
            $table->string('media_path')->nullable();              // downloaded copy (local disk)
            $table->string('status', 20)->default('received');    // received|sending|sent|delivered|read|failed
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('sent_by')->nullable();
            $table->timestamp('sent_at')->nullable()->index();     // WhatsApp timestamp
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });

        Schema::create('wa_conversation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->nullable();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_conversation_notes');
        Schema::dropIfExists('wa_messages');
        Schema::dropIfExists('wa_conversations');
    }
};
