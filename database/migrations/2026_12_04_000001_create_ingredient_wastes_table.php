<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ingredient wastage — raw materials a restaurant throws away (spoiled, past their date, spilled …). Until now the app could not
 * record it: an ingredient's stock only went down by recipes, so a kilo of rotten chicken stayed on the books as stock and the profit
 * never felt the loss. Owner decision 2026-12-02: wastage reduces net profit, the way other restaurant systems treat it.
 *
 * One row = one write-off. It carries the ingredient's cost per unit AT THAT MOMENT and the resulting loss, so the loss never changes
 * when a price changes later; the ingredient's name and unit are copied too, so the history survives the ingredient being deleted.
 * Additive only — nothing existing is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_wastes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->nullable()->constrained('ingredients')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ingredient_name', 100);
            $table->string('unit', 30)->nullable();
            $table->string('reason', 20); // spoiled | expired | spilled | other
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('loss', 12, 2)->default(0); // qty x unit_cost — what the business lost
            $table->string('note', 200)->nullable();
            $table->date('date');
            $table->timestamps();

            $table->index(['shop_id', 'date']);
            $table->index('ingredient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_wastes');
    }
};
