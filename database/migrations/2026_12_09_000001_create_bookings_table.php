<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "অগ্রিম বুকিং" for a shop that takes an advance on a pair/article and hands it over later (Roxie, 2026-12-09:
 * "customer chaile kono product er jonno advance kore book kore jaowa, baki tk dile ... checkout hoye invoice ber hoi").
 *
 * Deliberately NOT a second money system: a booking is an ordinary sale rung up at the counter with the advance as the
 * payment and the rest as the customer's due (PosController::performCheckout does all of that exactly as it always has),
 * so stock is set aside at once and cash / due / reports stay correct with no new accounting. This table only tags
 * WHICH sale is a booking, when the customer is expected, and whether it has been handed over — the balance is never
 * stored here, it is always worked out from the sale and the collections tagged to it (payments.sale_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->date('expected_date')->nullable();
            $table->string('status', 16)->default('open'); // open | delivered
            $table->timestamp('delivered_at')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();

            $table->unique('sale_id');
            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
