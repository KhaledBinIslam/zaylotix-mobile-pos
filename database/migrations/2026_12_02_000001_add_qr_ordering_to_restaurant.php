<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer self-ordering by QR (2026-12-02). Additive and harmless: a table gets an unguessable public token (null until
 * the owner opens the QR page, which fills it), and an order line remembers who added it ('staff' by default, 'qr' when
 * a customer sent it from the table's QR menu) so the kitchen and the cashier can see where it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->string('qr_token', 24)->nullable()->unique()->after('status');
        });
        Schema::table('table_order_items', function (Blueprint $table) {
            $table->string('source', 12)->default('staff')->after('product_name');
        });
    }

    public function down(): void
    {
        Schema::table('table_order_items', fn (Blueprint $t) => $t->dropColumn('source'));
        Schema::table('restaurant_tables', function (Blueprint $t) {
            $t->dropUnique(['qr_token']);
            $t->dropColumn('qr_token');
        });
    }
};
