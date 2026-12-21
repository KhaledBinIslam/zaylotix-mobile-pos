<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // feature discount_limit: the most a staff login may discount one bill,
    // as a percent of the bill's price total. NULL = never set. The column is
    // only ever read when the shop has the switch on, so adding it changes
    // nothing for any other shop.
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('max_discount_percent', 5, 2)->nullable()->after('permissions');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('max_discount_percent');
        });
    }
};
