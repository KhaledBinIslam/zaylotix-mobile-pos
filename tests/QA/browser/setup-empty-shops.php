<?php

/**
 * Creates two brand-new, completely EMPTY shops in the QA database (no products, customers, suppliers, sales…), every
 * feature switched on — one Bengali (01900000099), one English (01900000098), password qa1234 — so every page can be
 * opened in the "nothing found" state. Idempotent. Refuses any database but zaylotix_qa.
 *
 *   DB_DATABASE=zaylotix_qa php tests/QA/browser/setup-empty-shops.php
 */
chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::getDatabaseName() !== 'zaylotix_qa') {
    fwrite(STDERR, "REFUSING: not the QA database\n");
    exit(2);
}

use App\Models\Feature;
use App\Models\Shop;
use App\Models\User;

foreach ([['01900000099', 'bn', 'Empty Shop BN'], ['01900000098', 'en', 'Empty Shop EN']] as [$phone, $lang, $name]) {
    $shop = Shop::withoutGlobalScopes()->where('phone', $phone)->first() ?? Shop::create([
        'name' => $name, 'phone' => $phone, 'sales_mode' => 'both', 'lang' => $lang, 'plan' => 'trial', 'status' => 'active',
        'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addYear()->toDateString(),
        'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'vat_mode' => 'none', 'invoice_counter' => 1000, 'onboarded_at' => now(),
    ]);
    // every feature except the restaurant one (it turns the POS into the table-service screens)
    $shop->features()->sync(Feature::where('key', '!=', 'restaurant_tables')->pluck('id')->all());
    User::withoutGlobalScopes()->where('phone', $phone)->first() ?? User::create(['shop_id' => $shop->id, 'name' => 'Owner', 'phone' => $phone, 'password' => 'qa1234', 'role' => 'owner', 'lang' => $lang]);
    echo "shop #{$shop->id} {$name} ({$phone}, {$lang}) ready, ".$shop->features()->count()." features\n";
}
