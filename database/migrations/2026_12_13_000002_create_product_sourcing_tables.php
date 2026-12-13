<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product command center, phase 2:
 *  - product_potential_vendors: other vendors / supplier leads who could supply this product
 *    (price quote, MOQ, status contacted → quoted → sample → approved / rejected).
 *  - product_stock_requirements: "we need 500 pcs by 20 Dec" (target, date, who supplies it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_potential_vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedBigInteger('vendor_id')->nullable()->index(); // an existing vendor…
            $table->unsignedBigInteger('lead_id')->nullable()->index();   // …or a supplier lead
            $table->decimal('quote_price', 12, 2)->nullable();            // per unit
            $table->unsignedInteger('moq')->nullable();                   // minimum order quantity
            $table->string('status', 20)->default('contacted')->index();
            $table->text('note')->nullable();
            $table->unsignedInteger('added_by')->nullable();              // users.id is INT on this project
            $table->timestamps();
            $table->unique(['product_id', 'vendor_id']);
            $table->unique(['product_id', 'lead_id']);
        });

        Schema::create('product_stock_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('target_qty');
            $table->date('needed_by')->nullable();
            $table->unsignedBigInteger('potential_vendor_id')->nullable()->index(); // who will supply it
            $table->string('status', 20)->default('open')->index();                // open | done | cancelled
            $table->text('note')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stock_requirements');
        Schema::dropIfExists('product_potential_vendors');
    }
};
