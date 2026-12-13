<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product command center, phase 3: dropshippers the team pushes to run a campaign with a product.
 * Status is set by the admin (invited → agreed → running → stopped); orders are counted live from
 * real orders, so "got orders" is never typed in by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_campaign_dropshippers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->index();          // the dropshipper (users.id is INT)
            $table->string('status', 20)->default('invited')->index();
            $table->text('note')->nullable();
            $table->unsignedInteger('sent_count')->default(0);    // times "send to dropshipper" was used
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_campaign_dropshippers');
    }
};
