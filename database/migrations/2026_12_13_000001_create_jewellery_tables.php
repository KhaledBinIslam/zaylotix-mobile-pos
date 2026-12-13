<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jewellery (feature: jewellery). Two NEW tables only — no existing table changes.
 * A piece stays an ordinary product (stock, barcode, checkout, invoice all as usual); jewellery_items holds what makes its price,
 * and jewellery_rates holds the shop's rate per vori for the day. Saving a rate rewrites products.price from these two.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jewellery_items')) {
            Schema::create('jewellery_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('title', 120);
                $table->string('code', 40);
                $table->string('metal', 10);
                $table->string('grade', 10);
                $table->unsignedInteger('weight_points'); // 960 points = 1 vori
                $table->decimal('making_charge', 12, 2)->default(0);
                $table->decimal('stone_charge', 12, 2)->default(0);
                $table->timestamps();
                $table->index(['shop_id', 'metal', 'grade']);
                $table->unique(['shop_id', 'code']);
            });
        }
        if (! Schema::hasTable('jewellery_rates')) {
            Schema::create('jewellery_rates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
                $table->string('metal', 10);
                $table->string('grade', 10);
                $table->decimal('rate_per_vori', 12, 2);
                $table->timestamps();
                $table->unique(['shop_id', 'metal', 'grade']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jewellery_rates');
        Schema::dropIfExists('jewellery_items');
    }
};
