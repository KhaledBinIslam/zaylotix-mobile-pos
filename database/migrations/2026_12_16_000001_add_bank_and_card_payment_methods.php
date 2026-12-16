<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 'bank' and 'card' as ways a bill can be paid (feature pay_bank_card). Both columns are ENUMs on MySQL, so without this every such
 * checkout would fail there with "Data truncated". The full list of earlier values is repeated: an ENUM MODIFY replaces the whole list
 * (see 2026_11_25_000001 for what happens when one is left out). SQLite has no ENUM, only a CHECK constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sale_payments MODIFY method ENUM('cash','bkash','nagad','trade_credit','cod','gateway','bank','card')");
            DB::statement("ALTER TABLE sales MODIFY payment_mode ENUM('cash','bkash','nagad','credit','split','gateway','bank','card') NOT NULL DEFAULT 'cash'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA ignore_check_constraints = ON');
        }
    }

    public function down(): void
    {
        // no automatic narrowing: bills already paid by bank or card would lose how they were paid
    }
};
