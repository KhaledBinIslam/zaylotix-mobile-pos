<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New Valance (shoe_quick) — two NEW tables, nothing existing is touched (no column added or changed anywhere else, no backfill, no index on an
 * existing table). Harmless to run on a live production database; rollback = drop these two tables (nothing else refers to them).
 */
return new class extends Migration
{
    public function up(): void
    {
        // an old-stock void: the pairs that were taken out of the live stock, why, and the proof needed to put them back
        Schema::create('shoe_voided_stock', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id')->index();          // the business's MAIN shop (the stock is one pool)
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('product_variant_id')->index();
            $table->string('product_name');
            $table->string('variant_label')->nullable();
            $table->string('barcode')->nullable();
            $table->unsignedInteger('qty');
            $table->decimal('cost', 12, 2)->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->timestamp('last_activity_at')->nullable();       // the last sale / stock-in / exchange before the void
            $table->string('reason', 80);
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();     // null = the automatic run
            $table->timestamp('restored_at')->nullable();
            $table->unsignedBigInteger('restored_by')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'restored_at']);
        });

        // a restock, written down, so "same as last time" can repeat it and the labels can be printed for exactly what was received
        Schema::create('shoe_restock_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id')->index();          // the shop (branch) the restock was entered in
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->json('pattern');                                  // {"Black": {"36": 2, "37": 1}}
            $table->unsignedInteger('total_pairs');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shoe_restock_logs');
        Schema::dropIfExists('shoe_voided_stock');
    }
};
