<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant phase 2 (2026-12-03). Additive and harmless — every new column is nullable or has a default:
 *
 * - table_order_items: the kitchen's own steps (accepted, preparing; "ready" is the existing cooked_at), a per-line note
 *   ("less spicy") and the chosen options ("Large + extra cheese") exactly as they print on the kitchen ticket.
 * - products: what a menu item needs besides a name and a price — a description, how long it takes to prepare, which kitchen
 *   section cooks it (kitchen / bar / bakery) and its size variations and add-ons with their prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_order_items', function (Blueprint $table) {
            $table->timestamp('accepted_at')->nullable()->after('kot_printed_at');
            $table->timestamp('preparing_at')->nullable()->after('accepted_at');
            $table->string('note', 200)->nullable()->after('source');
            $table->string('options', 255)->nullable()->after('note');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('prep_minutes')->nullable();
            $table->string('kitchen_section', 12)->default('kitchen');
            $table->json('menu_variations')->nullable();
            $table->json('menu_addons')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['description', 'prep_minutes', 'kitchen_section', 'menu_variations', 'menu_addons']));
        Schema::table('table_order_items', fn (Blueprint $t) => $t->dropColumn(['accepted_at', 'preparing_at', 'note', 'options']));
    }
};
