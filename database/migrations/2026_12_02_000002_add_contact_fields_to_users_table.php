<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dropshipper profile → Contact tab:
 *  - support_phone: a number that is always reachable (WhatsApp preferred); can be the main one.
 *  - whatsapp_number: optional WhatsApp number.
 *  - show_support_on_invoice: print the support number on the invoice as the alternative number,
 *    so the delivery man can call it when the customer doesn't answer.
 * The shop / page name printed on invoices is the existing users.business_name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'support_phone')) {
                $table->string('support_phone', 20)->nullable();
            }
            if (!Schema::hasColumn('users', 'whatsapp_number')) {
                $table->string('whatsapp_number', 20)->nullable();
            }
            if (!Schema::hasColumn('users', 'show_support_on_invoice')) {
                $table->boolean('show_support_on_invoice')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['support_phone', 'whatsapp_number', 'show_support_on_invoice'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
