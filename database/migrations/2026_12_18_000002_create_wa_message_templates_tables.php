<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp message templates (admin panel).
 *
 * wa_message_templates  ready-made messages with placeholders such as {name}, {business_name},
 *                       {name|ভাই} (text after | is used when the value is empty).
 *                       audience decides where a template is offered:
 *                       general (everywhere) | lead | ecommerce_lead | dropshipper | supplier | marketer | nursing
 *                       (lead roles added in the Lead Manager can be used as an audience too).
 * wa_template_sends     every time an admin used a template (or wrote a free message) for someone:
 *                       who, which template, final text, and how it was sent.
 *
 * users.id is INT on this project, so user columns are unsignedInteger without a foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_message_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);                         // shown to admins, e.g. "Take Care invite"
            $table->string('audience', 30)->default('general')->index();
            $table->string('language', 5)->default('bn');        // bn | en
            $table->text('body');                                // message with {placeholders}
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('wa_template_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->nullable()->constrained('wa_message_templates')->nullOnDelete();
            $table->string('target_type', 30);                   // lead | ecommerce_lead | user | wa_conversation | phone
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('channel', 20)->default('wa_link');  // wa_link (opened WhatsApp) | crm (sent from the CRM) | copy
            $table->text('body');                                // the final text, after any edits
            $table->unsignedInteger('sent_by')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['target_type', 'target_id']);
        });

        $now = now();
        DB::table('wa_message_templates')->insert([
            [
                'name' => 'সাধারণ শুভেচ্ছা',
                'audience' => 'general',
                'language' => 'bn',
                'body' => "আসসালামু আলাইকুম {name|ভাই}! কেমন আছেন?\n\nআমি {admin_name}, ResellerBrain টিম থেকে বলছি।",
                'sort_order' => 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                // Same text as the Take Care button in the Lead Manager.
                'name' => 'Take Care ফর্ম আমন্ত্রণ',
                'audience' => 'lead',
                'language' => 'bn',
                'body' => implode("\n", [
                    'আসসালামু আলাইকুম {name|ভাই}! কেমন আছেন?',
                    '',
                    '{inactive_situation}',
                    '',
                    'আমরা চাই, আপনি ResellerBrain-এর মাধ্যমে সফলভাবে নিজের ব্যবসা শুরু করুন।',
                    '',
                    'আমাদের *Take Care Funnel-এর* মাধ্যমে টিম আপনাকে ধাপে ধাপে গাইড করবে এবং প্রয়োজনীয় সহযোগিতা দেবে, যেন আপনি সফলভাবে প্রথম Order Generate করে নিজের প্রথম Profit অর্জন করতে পারেন, ইনশাআল্লাহ।',
                    '',
                    'আপনার বর্তমান অবস্থা ও প্রয়োজন বুঝতে নিচের ছোট Form-টি পূরণ করুন। আমাদের টিম শীঘ্রই আপনার সাথে যোগাযোগ করবে।',
                    '',
                    '👉 {take_care_link}',
                    '',
                    '*আপনার প্রথম Order ও প্রথম Profit অর্জনের যাত্রায় ResellerBrain টিম আপনার পাশে আছে।* ❤️',
                    '',
                    '*লগইন করতে কোনো সমস্যা হলে Login Page থেকে WhatsApp-এ আমাদের সাথে যোগাযোগ করুন।* আমরা আপনাকে সহযোগিতা করব।',
                    '',
                    'ধন্যবাদ,',
                    'ResellerBrain Team',
                ]),
                'sort_order' => 2,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'ইকমার্স ওয়েবসাইট — ফলো আপ',
                'audience' => 'ecommerce_lead',
                'language' => 'bn',
                'body' => "আসসালামু আলাইকুম {name|ভাই}!\n\nআপনি ResellerBrain-এ নিজের ই-কমার্স ওয়েবসাইট নিয়ে আগ্রহ দেখিয়েছেন ({ecom_lead_type})। আপনার সুবিধামতো সময়ে আমরা বিস্তারিত জানাতে চাই।\n\nকখন কথা বললে আপনার সুবিধা হয়?\n\nধন্যবাদ,\n{admin_name}, ResellerBrain Team",
                'sort_order' => 3,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'ড্রপশিপার — খোঁজখবর',
                'audience' => 'dropshipper',
                'language' => 'bn',
                'body' => "আসসালামু আলাইকুম {name|ভাই}! কেমন আছেন?\n\nResellerBrain-এ আপনার কাজ কেমন চলছে? কোনো সমস্যা বা প্রশ্ন থাকলে জানাবেন, আমরা সাহায্য করব।\n\n👉 {panel_link}\n\nধন্যবাদ,\nResellerBrain Team",
                'sort_order' => 4,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_template_sends');
        Schema::dropIfExists('wa_message_templates');
    }
};
