<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // feature payment_accounts: which account (bKash number, bank account, cash drawer...) money lands in, per branch.
    public function up(): void
    {
        Schema::create('payment_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20);            // cash | bkash | nagad | bank | card
            $table->string('name', 100);
            $table->string('number', 60)->nullable(); // wallet number / bank account no.
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['shop_id', 'method']);
        });

        // money the owner adds to / takes from / moves between accounts by hand
        Schema::create('payment_account_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_account_id')->constrained('payment_accounts')->cascadeOnDelete();
            $table->string('direction', 3);           // in | out
            $table->string('kind', 12);               // add | take | transfer
            $table->decimal('amount', 14, 2);
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->timestamps();
            $table->index(['payment_account_id', 'date']);
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable()->after('method');
        });
    }

    public function down(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropColumn('payment_account_id');
        });
        Schema::dropIfExists('payment_account_entries');
        Schema::dropIfExists('payment_accounts');
    }
};
