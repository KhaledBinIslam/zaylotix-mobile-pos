<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The money a stock-in screen moves. The stock-in sheet, the opening-stock grid and the supplier-lot sheet take goods in and — when a supplier
 * and a payment method are picked — pay for them (cash or bank) or put the price on the supplier's account (credit), through
 * SupplierPayable::apply(). That changed the cash / bank / payable balances but left no record of WHEN, HOW and HOW MUCH, so the double-entry
 * books could not show it (a purchase entered on the Purchases screen has its own row; these did not).
 *
 * One row = one payment event, written at the one place the money moves, in the same transaction. Additive only: nothing existing is altered,
 * no balance is computed from this table, and history before it cannot be recovered (the method was never saved).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_in_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 10); // cash | bank | credit
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->timestamps();

            $table->index(['shop_id', 'date']);
            $table->index('supplier_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_in_payments');
    }
};
