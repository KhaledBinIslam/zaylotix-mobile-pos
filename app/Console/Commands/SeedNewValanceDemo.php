<?php

namespace App\Console\Commands;

use App\Http\Controllers\App\ExpenseController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\PosController;
use App\Http\Controllers\App\ReturnController;
use App\Http\Controllers\App\Shoe\ShoeProductController;
use App\Http\Controllers\App\SupplierPaymentController;
use App\Http\Controllers\App\CashTransactionController;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * New Valance — DEMO history (2026-12-05): about six months of believable shoe-shop trading, so the owner (and a client being shown the app) sees a shop that
 * has been running: ~45 articles in Ladies / Gents / Baby / Accessories with colour x size stock, restocks every week, two counters selling every day with
 * bargained prices (the POS auto-discount), bKash/Nagad/cash, named customers with a little due that gets collected, exchanges and returns, rent / salaries /
 * bills, cash put in by the owner, a few slow articles that fall into the 3-month old-stock rule.
 *
 * NOTHING is written around the app: every row goes through the same code a person's tap does (ShoeProductController add / restock, PosController::performCheckout,
 * ReturnController, ExpenseController, PaymentController, SupplierPaymentController, CashTransactionController), only with the clock set to the day it "happened". So stock,
 * cash, bank, dues, payables, invoice numbers and the activity log all agree with each other — there is no second, hand-made version of the books.
 *
 * Safe by construction: it only ever touches the three shops of ONE New Valance account (found by the owner's phone). With data already present it refuses unless
 * --clear is given; --clear removes the account's trading data first (never the shops, the owner login, the features or the category/unit lists).
 *
 *   php artisan shop:demo-newvalance --dry-run
 *   php artisan shop:demo-newvalance --clear            # wipe + rebuild (the first run on an empty account needs no flag)
 *   php artisan shop:demo-newvalance --clear --wipe-only # hand-over day: remove all demo data, leave the empty shop
 */
class SeedNewValanceDemo extends Command
{
    protected $signature = 'shop:demo-newvalance {--phone=01900777001 : the owner\'s login phone of the New Valance account}
        {--months=6 : how far back the history starts}
        {--days= : history length in days instead of months (used by the tests)}
        {--seed=20261204 : the random seed (same seed = same shop)}
        {--clear : wipe the account\'s trading data first (catalog, sales, stock, cash, customers...) and rebuild}
        {--wipe-only : with --clear: remove the demo data and stop — the shop is handed to the client empty}
        {--dry-run : show what would happen, write nothing}';

    protected $description = 'New Valance demo: ~6 months of realistic shoe-shop history through the real app code (clock set per day). --clear rebuilds.';

    /** tables that hold a shop's SETTINGS / identity, never wiped by --clear */
    private const KEEP = ['users', 'shop_features', 'shop_backups', 'subscription_payments', 'payment_gateway_credentials', 'whatsapp_credentials', 'whatsapp_message_templates',
        'ambassador_commissions', 'ambassador_shop_assignments', 'product_categories', 'units', 'size_sets', 'expense_categories'];

    private const LADIES = ['36', '37', '38', '39', '40', '41'];

    private const GENTS = ['39', '40', '41', '42', '43', '44', '45'];

    private const SIZE_W = [
        'L' => ['36' => .08, '37' => .20, '38' => .27, '39' => .25, '40' => .14, '41' => .06],
        'G' => ['39' => .07, '40' => .14, '41' => .22, '42' => .26, '43' => .19, '44' => .09, '45' => .03],
    ];

    /**
     * [name, category, MRP, cost, colours, sizes, popularity 1-10, intro month, supplier index]
     * 'sizes' of a kids' article are its own range; accessories use the single size "Free".
     */
    private function catalog(): array
    {
        $k = fn (int $a, int $b) => array_map('strval', range($a, $b));

        return [
            // Ladies
            ['Lady Block Heel 3 inch', 'Ladies', 1890, 1050, ['Black', 'Beige', 'Rose'], self::LADIES, 9, 0, 0],
            ['Lady Stiletto Party', 'Ladies', 2290, 1300, ['Black', 'Gold', 'Silver'], self::LADIES, 6, 0, 0],
            ['Lady Flat Sandal', 'Ladies', 790, 420, ['Brown', 'Beige', 'White', 'Black'], self::LADIES, 10, 0, 1],
            ['Lady Wedge Comfort', 'Ladies', 1490, 820, ['Black', 'Beige', 'Khaki'], self::LADIES, 6, 0, 1],
            ['Lady Ballerina', 'Ladies', 990, 520, ['Red', 'Black', 'Pink'], self::LADIES, 7, 0, 1],
            ['Lady Platform Sneaker', 'Ladies', 1790, 980, ['White', 'Pink', 'Black'], self::LADIES, 8, 0, 2],
            ['Lady Kolhapuri', 'Ladies', 690, 360, ['Brown', 'Black', 'Mustard'], self::LADIES, 7, 0, 1],
            ['Lady Loafer Soft', 'Ladies', 1290, 700, ['Black', 'Brown', 'Beige'], self::LADIES, 7, 0, 2],
            ['Lady Slide Cushion', 'Ladies', 590, 300, ['Pink', 'White', 'Black', 'Blue'], self::LADIES, 9, 1, 2],
            ['Bridal Heel Gold', 'Ladies', 2990, 1700, ['Gold', 'Silver'], self::LADIES, 3, 0, 0],
            ['Lady Ankle Boot', 'Ladies', 2490, 1400, ['Black', 'Brown'], self::LADIES, 5, 3, 0],
            ['Lady Pearl Flat', 'Ladies', 1090, 570, ['White', 'Beige', 'Pink'], self::LADIES, 6, 2, 1],
            // Gents
            ['Gents Oxford Formal', 'Gents', 2590, 1450, ['Black', 'Brown'], self::GENTS, 8, 0, 3],
            ['Gents Derby Leather', 'Gents', 2290, 1250, ['Black', 'Brown'], self::GENTS, 7, 0, 3],
            ['Gents Loafer Classic', 'Gents', 1990, 1100, ['Black', 'Brown', 'Khaki'], self::GENTS, 9, 0, 3],
            ['Gents Tassel Loafer', 'Gents', 2190, 1200, ['Black', 'Brown'], self::GENTS, 3, 0, 3],
            ['Gents Casual Sneaker', 'Gents', 1690, 900, ['White', 'Black', 'Blue'], self::GENTS, 10, 0, 2],
            ['Gents Sports Runner', 'Gents', 1490, 800, ['Black', 'Blue', 'Green'], self::GENTS, 8, 0, 2],
            ['Gents Sandal Leather', 'Gents', 990, 520, ['Black', 'Brown'], self::GENTS, 9, 0, 4],
            ['Gents Kolhapuri', 'Gents', 890, 470, ['Brown', 'Black'], self::GENTS, 6, 0, 4],
            ['Gents Slide', 'Gents', 490, 250, ['Black', 'Blue'], self::GENTS, 9, 0, 4],
            ['Gents Chelsea Boot', 'Gents', 2890, 1650, ['Black', 'Brown'], self::GENTS, 5, 3, 3],
            ['Gents Canvas', 'Gents', 1190, 620, ['White', 'Black', 'Khaki'], self::GENTS, 7, 1, 2],
            ['Gents Formal Slip-on', 'Gents', 1890, 1020, ['Black'], self::GENTS, 4, 0, 3],
            ['Gents Jogger Pro', 'Gents', 1790, 960, ['Black', 'Green'], self::GENTS, 7, 2, 2],
            ['Gents Office Moccasin', 'Gents', 2090, 1130, ['Black', 'Brown'], self::GENTS, 6, 4, 3],
            // Baby
            ['Baby School Shoe', 'Baby', 890, 470, ['Black'], $k(24, 30), 8, 0, 4],
            ['Baby Sandal Velcro', 'Baby', 590, 300, ['Brown', 'Blue', 'Pink'], $k(20, 28), 8, 0, 4],
            ['Baby Sneaker Light', 'Baby', 790, 410, ['White', 'Pink', 'Blue'], $k(22, 30), 7, 0, 2],
            ['Baby Cartoon Slide', 'Baby', 390, 190, ['Blue', 'Pink', 'Red'], $k(18, 26), 3, 0, 4],
            ['Baby Party Shoe', 'Baby', 990, 520, ['Gold', 'Silver', 'Rose'], $k(20, 28), 5, 1, 0],
            ['Baby Sports', 'Baby', 690, 360, ['Blue', 'Green', 'Red'], $k(22, 30), 6, 2, 2],
            // Accessories
            ['Shoe Polish Black', 'Accessories', 150, 70, [], ['Free'], 6, 0, 5],
            ['Shoe Polish Brown', 'Accessories', 150, 70, [], ['Free'], 4, 0, 5],
            ['Shoe Lace Pair', 'Accessories', 80, 35, [], ['Free'], 5, 0, 5],
            ['Insole Gel', 'Accessories', 250, 110, [], ['Free'], 5, 0, 5],
            ['Socks Gents 3-pack', 'Accessories', 290, 150, [], ['Free'], 7, 0, 5],
            ['Socks Ladies 3-pack', 'Accessories', 240, 120, [], ['Free'], 5, 0, 5],
            ['Shoe Brush', 'Accessories', 120, 55, [], ['Free'], 3, 1, 5],
            ['Shoe Horn Steel', 'Accessories', 90, 40, [], ['Free'], 2, 1, 5],
        ];
    }

    /** the slow ones: no sale and no restock after this many days from the start (they end up 3+ months idle / just inside the 14-day warning) */
    private const DEAD_AFTER = ['Bridal Heel Gold' => .46, 'Gents Tassel Loafer' => .44, 'Baby Cartoon Slide' => .47];

    private const WARN_AFTER = ['Lady Kolhapuri' => .58, 'Gents Formal Slip-on' => .57];

    private const SUPPLIERS = [
        ['Rahman Footwear Traders', '01711000101'], ['Dhaka Leather House', '01811000102'], ['Star Sports Shoe Co.', '01911000103'],
        ['Kamal Boot & Shoe', '01611000104'], ['Mirpur Sandal Mart', '01511000105'], ['City Accessories Wholesale', '01311000106'],
    ];

    private const CUSTOMER_NAMES = ['Rafiq Ahmed', 'Nusrat Jahan', 'Tanvir Hasan', 'Sadia Islam', 'Mahmudul Karim', 'Farhana Akter', 'Shakil Mia', 'Rumana Begum', 'Imran Hossain',
        'Tania Sultana', 'Jahid Alam', 'Mitu Rani', 'Sohel Rana', 'Lipi Khatun', 'Abul Kashem', 'Shirin Akter', 'Naeem Uddin', 'Popy Das', 'Habib Rahman', 'Moni Chowdhury',
        'Arif Billah', 'Jesmin Ara', 'Kabir Hossain', 'Sumi Akter'];

    private int $mainId;

    /** @var int[] counter shop ids, in order */
    private array $counters = [];

    private User $owner;

    /** @var array<string, array<string, mixed>> article state by name */
    private array $art = [];

    /** @var Supplier[] */
    private array $suppliers = [];

    /** @var array<int, array<int, Customer>> counter id => customers */
    private array $customers = [];

    /** @var array<int, array{sale: int, counter: int, day: string, items: array, done: bool}> recent sales that may come back */
    private array $recent = [];

    /** @var array<int, array{customer: int, counter: int, due: float, day: string}> */
    private array $openDues = [];

    /** @var array<int, array{supplier: int, amount: float, day: string}> */
    private array $openPayables = [];

    private array $stats = ['sales' => 0, 'pairs' => 0, 'returns' => 0, 'exchanges' => 0, 'restocks' => 0, 'articles' => 0, 'expenses' => 0, 'deposits' => 0, 'collections' => 0, 'supplier_pay' => 0];

    private array $errors = [];

    private ?ExpenseCategory $dummy = null;

    public function handle(): int
    {
        mt_srand((int) $this->option('seed'));
        config(['session.driver' => 'array']);

        $main = Shop::withoutGlobalScopes()->where('phone', (string) $this->option('phone'))->first();
        if (! $main) {
            $this->error('New Valance শপ পাওয়া যায়নি — আগে shop:setup-newvalance চালান।');

            return self::FAILURE;
        }
        $this->mainId = $main->id;
        $this->counters = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->pluck('id')->all();
        if (count($this->counters) < 2) {
            $this->error('দুটো কাউন্টার নেই — আগে shop:setup-newvalance চালান।');

            return self::FAILURE;
        }
        $this->counters = array_slice($this->counters, 0, 2);
        $ids = array_merge([$main->id], $this->counters);
        $this->owner = User::withoutGlobalScopes()->where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();

        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count();
        $products = Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->withTrashed()->count();
        $this->line("শপ: {$main->name} (#{$main->id}), কাউন্টার #{$this->counters[0]} ও #{$this->counters[1]} — এখন {$products}টা পণ্য, {$sales}টা বিক্রি আছে।");

        $months = max(1, (int) $this->option('months'));
        $start = $this->option('days') ? Carbon::today()->subDays(max(3, (int) $this->option('days')))->startOfDay() : Carbon::today()->subMonths($months)->startOfDay();
        $days = $start->diffInDays(Carbon::today()) + 1;
        $this->line('ইতিহাস: '.$start->toDateString().' থেকে আজ পর্যন্ত ('.$days.' দিন), ~'.count($this->catalog()).'টা আর্টিকেল।');

        if (($sales > 0 || $products > 0) && ! $this->option('clear')) {
            $this->error('এই অ্যাকাউন্টে আগেই ডেটা আছে। মুছে নতুন করে বানাতে --clear দিন।');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('dry-run — কিছু লেখা হয়নি।'.($this->option('clear') ? ' (--clear দিলে আগে এই অ্যাকাউন্টের ট্রেডিং ডেটা মোছা হত।)' : ''));

            return self::SUCCESS;
        }

        if ($this->option('wipe-only') && ! $this->option('clear')) {
            $this->error('--wipe-only মুছে ফেলে — তাই সাথে --clear দিতে হবে (ইচ্ছাকৃতভাবে, ভুল করে নয়)।');

            return self::FAILURE;
        }
        if ($this->option('clear')) {
            $this->wipe($ids);
        }
        if ($this->option('wipe-only')) {
            $this->info('✅ ডেমো ডেটা মুছে ফেলা হয়েছে — শপ এখন খালি, ক্লায়েন্টকে দেওয়ার জন্য তৈরি।');

            return self::SUCCESS;
        }

        $this->boot_context();
        $t0 = microtime(true);
        $this->seed($start);
        Carbon::setTestNow();
        Tenancy::clear();

        // the old-stock rule: let the real command move the idle articles into "Old stock" (undoable there)
        Artisan::call('shoe:void-old-stock');
        $this->line(trim(Artisan::output()));

        $this->report($ids, microtime(true) - $t0);

        return count($this->errors) > max(5, $this->stats['sales'] * 0.02) ? self::FAILURE : self::SUCCESS;
    }

    // ---------------------------------------------------------------- wipe

    private function wipe(array $ids): void
    {
        $this->warn('মুছছি: এই অ্যাকাউন্টের ক্যাটালগ, বিক্রি, স্টক, ক্যাশ, কাস্টমার... (শপ, মালিকের লগইন, ফিচার ও ক্যাটাগরি থাকবে)');
        // every table that carries a shop_id (portable: MariaDB in production, SQLite in the tests)
        // ONLY this application's own database: on a shared MariaDB server the schema builder also lists the tables of every other database
        $own = [DB::connection()->getDatabaseName(), 'main', null];
        $tables = collect(Schema::getTables())->filter(fn ($t) => in_array($t['schema'] ?? null, $own, true))->pluck('name')
            ->filter(fn ($t) => Schema::hasColumn($t, 'shop_id'))->values()->all();
        if (count($tables) < 30 || in_array('shops', $tables, true)) { // a sanity stop: the app has ~85 shop-scoped tables, and the shops table itself is never one of them
            throw new \RuntimeException('unexpected table list ('.count($tables).') — nothing was deleted');
        }
        Schema::disableForeignKeyConstraints(); // outside the transaction (SQLite ignores the switch inside one)
        DB::beginTransaction();
        try {
            foreach ($tables as $t) {
                if (in_array($t, self::KEEP, true)) {
                    continue;
                }
                DB::table($t)->whereIn('shop_id', $ids)->delete();
            }
            if (Schema::hasTable('article_series_counters')) {
                DB::table('article_series_counters')->whereIn('main_shop_id', $ids)->delete();
            }
            DB::table('shops')->whereIn('id', $ids)->update(['cash_balance' => 0, 'bank_balance' => 0, 'invoice_counter' => 1000]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        Tenancy::forgetShopCache();
    }

    // ---------------------------------------------------------------- context helpers

    private function boot_context(): void
    {
        Auth::guard('web')->setUser($this->owner);
        Tenancy::forgetShopCache();
    }

    private function at(int $shopId): void
    {
        Tenancy::forgetShopCache();
        Tenancy::set($shopId);
    }

    private function req(string $method, array $payload): Request
    {
        $r = Request::create('/demo', $method, $payload);
        $r->setUserResolver(fn () => $this->owner);
        $r->headers->set('Accept', 'application/json');
        app()->instance('request', $r);

        return $r;
    }

    private function oops(string $what, \Throwable $e): void
    {
        $msg = $what.': '.Str::limit($e instanceof \Illuminate\Validation\ValidationException ? implode(' | ', collect($e->errors())->flatten()->all()) : $e->getMessage(), 160);
        $this->errors[$msg] = ($this->errors[$msg] ?? 0) + 1;
    }

    /** make sure the counter can pay $amount from cash/bank — the owner "puts cash in", exactly like in life */
    private function fund(int $shopId, string $method, float $amount): void
    {
        $this->at($shopId);
        $shop = Shop::withoutGlobalScopes()->find($shopId);
        $have = (float) ($method === 'bank' ? $shop->bank_balance : $shop->cash_balance);
        if ($have >= $amount + 2000) {
            return;
        }
        $put = ceil(($amount - $have + 20000 + mt_rand(0, 30000)) / 5000) * 5000;
        $this->cash($shopId, 'deposit', $put, 'মালিক টাকা জমা দিলেন');
        if ($method === 'bank') {
            $this->cash($shopId, 'cash_to_bank', $put, 'ব্যাংকে জমা');
        }
        $this->stats['deposits']++;
    }

    /** month end: the owner takes some cash home and banks some, so the till does not just pile up */
    private function sweepCash(int $shopId): void
    {
        $this->at($shopId);
        $cash = (float) Shop::withoutGlobalScopes()->whereKey($shopId)->value('cash_balance');
        if ($cash <= 120000) {
            return;
        }
        $excess = $cash - 80000;
        $this->cash($shopId, 'cash_to_bank', floor($excess * 0.45 / 1000) * 1000, 'ব্যাংকে জমা');
        $this->cash($shopId, 'withdraw', floor($excess * 0.4 / 1000) * 1000, 'মালিক নিলেন');
    }

    private function cash(int $shopId, string $type, float $amount, string $note): void
    {
        $this->at($shopId);
        try {
            app(CashTransactionController::class)->store($this->req('POST', ['type' => $type, 'amount' => $amount, 'note' => $note]));
        } catch (\Throwable $e) {
            $this->oops('cash '.$type, $e);
        }
    }

    // ---------------------------------------------------------------- the story

    private function seed(Carbon $start): void
    {
        $c1 = $this->counters[0];
        $c2 = $this->counters[1];
        $today = Carbon::today();

        Carbon::setTestNow($start->copy()->setTime(9, 20));
        $this->at($c1);
        // categories exist already from the setup; make sure they do (the Add product page shows these chips)
        $cat = [];
        foreach (['Ladies', 'Gents', 'Baby', 'Accessories'] as $n) {
            $cat[$n] = ProductCategory::where('name_en', $n)->orWhere('name', $n)->first() ?? ProductCategory::create(['name' => $n, 'name_en' => $n]);
        }
        foreach (self::SUPPLIERS as $i => [$name, $phone]) {
            $this->suppliers[$i] = Supplier::firstOrCreate(['name' => $name], ['phone' => $phone]);
        }
        foreach ([$c1, $c2] as $cid) {
            $this->at($cid);
            $this->customers[$cid] = [];
            foreach (array_slice(self::CUSTOMER_NAMES, $cid === $c1 ? 0 : 12, 12) as $name) {
                $this->customers[$cid][] = Customer::create(['name' => $name, 'phone' => '01'.[7, 8, 9, 6][mt_rand(0, 3)].str_pad((string) mt_rand(1000000, 99999999), 8, '0'), 'due' => 0]);
            }
        }

        // opening: owner puts the starting capital in, part of it to the bank
        $this->cash($c1, 'deposit', 1200000, 'শুরুর মূলধন');
        $this->cash($c1, 'cash_to_bank', 350000, 'ব্যাংকে রাখা');
        $this->cash($c2, 'deposit', 300000, 'শুরুর মূলধন');
        $this->cash($c2, 'cash_to_bank', 100000, 'ব্যাংকে রাখা');

        // build the article table
        $rank = 0;
        foreach ($this->catalog() as $i => [$name, $catName, $mrp, $cost, $colors, $sizes, $pop, $intro, $sup]) {
            $this->art[$name] = [
                'i' => $i, 'name' => $name, 'cat' => $cat[$catName]->id, 'catName' => $catName, 'mrp' => $mrp, 'cost' => $cost, 'colors' => $colors, 'sizes' => $sizes,
                'pop' => $pop, 'intro' => $intro, 'sup' => $sup, 'in' => false, 'stock' => [], 'map' => [], 'last_restock' => null,
                'stop' => self::DEAD_AFTER[$name] ?? self::WARN_AFTER[$name] ?? null,
            ];
        }

        $totalDays = $start->diffInDays($today) + 1;
        $monthFactor = [1 => 1.0, 2 => 1.0, 3 => 1.1, 4 => 1.15, 5 => 1.1, 6 => .9, 7 => .85, 8 => .9, 9 => 1.0, 10 => 1.2, 11 => 1.1, 12 => 1.3];
        $dowBase = [0 => 11, 1 => 9, 2 => 9, 3 => 10, 4 => 12, 5 => 15, 6 => 12]; // Carbon: 0 = Sunday ... 5 = Friday, 6 = Saturday
        $hourW = [10 => 4, 11 => 7, 12 => 8, 13 => 7, 14 => 6, 15 => 7, 16 => 10, 17 => 12, 18 => 13, 19 => 12, 20 => 9, 21 => 3];

        for ($d = 0; $d < $totalDays; $d++) {
            $day = $start->copy()->addDays($d);
            $frac = $totalDays > 1 ? $d / ($totalDays - 1) : 1;
            $dayStr = $day->toDateString();

            // new articles come in as their month arrives
            $monthIdx = (int) floor($start->diffInMonths($day));
            foreach ($this->art as $name => $a) {
                if (! $a['in'] && $a['intro'] <= $monthIdx && ($d === 0 || $day->day >= 3)) {
                    Carbon::setTestNow($day->copy()->setTime(10, mt_rand(0, 40)));
                    $this->introduce($name, $d === 0 ? 1.0 : 0.6);
                }
            }

            // weekly: top the shelf up where the popular cells ran out (Mondays)
            if ($day->dayOfWeek === Carbon::MONDAY && $d > 0) {
                Carbon::setTestNow($day->copy()->setTime(10, mt_rand(5, 40)));
                $this->weeklyRestock($frac);
            }
            // monthly money events
            if ($day->day === 1 || $d === 0) {
                $this->monthlyExpenses($day, $d === 0);
            }
            if ($day->day === 8) {
                Carbon::setTestNow($day->copy()->setTime(11, 10));
                $this->expense($c1, 'Electricity', mt_rand(5200, 8800), 'cash', 'বিদ্যুৎ বিল');
                $this->expense($c2, 'Electricity', mt_rand(3100, 5200), 'cash', 'বিদ্যুৎ বিল');
            }
            if ($day->dayOfWeek === Carbon::SATURDAY) {
                Carbon::setTestNow($day->copy()->setTime(11, 30));
                $this->expense($c1, 'Tea & snacks', mt_rand(500, 1400), 'cash', 'চা-নাস্তা');
                $this->expense($c2, 'Tea & snacks', mt_rand(400, 1100), 'cash', 'চা-নাস্তা');
                if (mt_rand(0, 2) === 0) {
                    $this->expense($c1, 'Transport', mt_rand(400, 2000), 'cash', 'মাল আনার ভাড়া');
                }
            }
            if ($day->day === 25) {
                Carbon::setTestNow($day->copy()->setTime(18, 40));
                foreach ([$c1, $c2] as $cid) {
                    $this->sweepCash($cid);
                }
            }

            // today's sales
            $n = $dowBase[$day->dayOfWeek] * ($monthFactor[$day->month] ?? 1) * (0.78 + mt_rand(0, 44) / 100) * (0.8 + 0.2 * min(1, $d / 20)); // a slower first weeks
            $n = (int) round($n);
            $times = [];
            for ($i = 0; $i < $n; $i++) {
                $h = $this->pick($hourW);
                $times[] = $day->copy()->setTime((int) $h, mt_rand(0, 59), mt_rand(0, 59));
            }
            usort($times, fn ($x, $y) => $x <=> $y);
            if ($day->isSameDay($today)) {
                $limit = Carbon::now()->subMinutes(5);
                $times = array_values(array_filter($times, fn ($t) => $t < $limit));
            }
            foreach ($times as $t) {
                Carbon::setTestNow($t);
                $this->sell($t, $frac);
            }

            // exchanges / returns a day or few after a sale
            Carbon::setTestNow($day->copy()->setTime(mt_rand(12, 19), mt_rand(0, 59)));
            $this->maybeReturn($day);
            // dues collected and credit stock-ins paid
            $this->collect($day);
            $this->payCredit($day);

            if (($d + 1) % 30 === 0) {
                $this->line('  … '.($d + 1).'/'.$totalDays.' দিন, '.$this->stats['sales'].'টা বিক্রি');
            }
        }
    }

    private function pick(array $weights): int|string
    {
        $sum = array_sum($weights);
        $r = mt_rand(0, (int) ($sum * 1000)) / 1000;
        foreach ($weights as $k => $w) {
            $r -= $w;
            if ($r <= 0) {
                return $k;
            }
        }

        return array_key_last($weights);
    }

    // ---------------------------------------------------------------- stock

    private function cells(array $a, float $depth): array
    {
        $colors = $a['colors'] ?: [null];
        $w = $a['catName'] === 'Ladies' ? self::SIZE_W['L'] : ($a['catName'] === 'Gents' ? self::SIZE_W['G'] : null);
        $cells = [];
        foreach ($colors as $ci => $color) {
            foreach ($a['sizes'] as $size) {
                $sw = $w ? ($w[$size] ?? .1) : (1 / max(1, count($a['sizes'])));
                $share = $a['catName'] === 'Accessories' ? 1 : $sw * count($a['sizes']);
                $base = $a['catName'] === 'Accessories' ? mt_rand(10, 30) : (1 + $a['pop'] / 4) * $share * $depth * (1.2 - $ci * .2);
                $qty = $a['catName'] === 'Accessories' ? (int) $base : max(1, (int) round($base + mt_rand(-1, 1) * .4));
                $cells[] = ['color' => $color ?? '', 'size' => $size, 'qty' => min(8, $qty)];
            }
        }

        return $cells;
    }

    private function payFor(string $name, int $pairs): array
    {
        $a = $this->art[$name];
        $cost = $pairs * $a['cost'];
        $r = mt_rand(1, 100);
        if ($r <= 28) {
            return ['supplier_id' => $this->suppliers[$a['sup']]->id, 'payment_method' => 'credit', 'cost' => $cost, 'credit' => true];
        }
        $m = $r <= 70 ? 'cash' : 'bank';
        $this->fund($this->counters[0], $m, $cost);

        return ['supplier_id' => $this->suppliers[$a['sup']]->id, 'payment_method' => $m, 'cost' => $cost, 'credit' => false];
    }

    private function introduce(string $name, float $depth): void
    {
        $a = &$this->art[$name];
        $cells = $this->cells($a, $depth);
        $pairs = array_sum(array_column($cells, 'qty'));
        $pay = $this->payFor($name, $pairs);
        $this->at($this->counters[0]);
        try {
            $res = app(ShoeProductController::class)->store($this->req('POST', [
                'name' => $name, 'category_id' => $a['cat'], 'price' => $a['mrp'], 'cost' => $a['cost'], 'supplier_id' => $pay['supplier_id'], 'payment_method' => $pay['payment_method'], 'cells' => $cells,
            ]));
            $body = json_decode($res->getContent(), true);
            if (! ($body['ok'] ?? false)) {
                $this->oops('add '.$name, new \RuntimeException($body['message'] ?? $res->getContent()));

                return;
            }
            $a['in'] = true;
            $this->stats['articles']++;
            $this->afterStock($a, $cells);
            if ($pay['credit']) {
                $this->openPayables[] = ['supplier' => $pay['supplier_id'], 'amount' => $pay['cost'], 'day' => Carbon::now()->toDateString()];
            }
        } catch (\Throwable $e) {
            $this->oops('add '.$name, $e);
        }
    }

    private function afterStock(array &$a, array $cells): void
    {
        $prodIds = Product::withoutGlobalScopes()->where('name', $a['name'])->whereIn('shop_id', array_merge([$this->mainId], $this->counters))->pluck('id');
        $vars = ProductVariant::withoutGlobalScopes()->whereIn('product_id', $prodIds)->whereIn('shop_id', $this->counters)->whereNull('deleted_at')->get(['id', 'shop_id', 'product_id', 'color', 'size', 'barcode']);
        foreach ($vars as $v) {
            $key = ($v->color ?? '').'|'.$v->size;
            $a['map'][$key][$v->shop_id] = ['pid' => $v->product_id, 'vid' => $v->id];
        }
        foreach ($cells as $c) {
            $key = $c['color'].'|'.$c['size'];
            $a['stock'][$key] = ($a['stock'][$key] ?? 0) + $c['qty'];
        }
    }

    private function weeklyRestock(float $frac): void
    {
        $done = 0;
        $order = array_keys($this->art);
        shuffle($order);
        foreach ($order as $name) {
            $a = &$this->art[$name];
            if (! $a['in'] || ($a['stop'] !== null && $frac > $a['stop'])) {
                continue;
            }
            $total = array_sum($a['stock']);
            $w = $a['catName'] === 'Ladies' ? self::SIZE_W['L'] : ($a['catName'] === 'Gents' ? self::SIZE_W['G'] : null);
            $cells = [];
            foreach ($a['stock'] as $key => $left) {
                [$color, $size] = explode('|', $key);
                $lowLimit = $a['catName'] === 'Accessories' ? 4 : 1;
                $sw = $w ? ($w[$size] ?? .1) : 1;
                if ($left <= $lowLimit && ($a['catName'] === 'Accessories' || $sw >= .09 || $a['catName'] === 'Baby')) {
                    $cells[] = ['color' => $color, 'size' => $size, 'qty' => $a['catName'] === 'Accessories' ? mt_rand(12, 30) : mt_rand(3, 6)];
                }
            }
            if (! $cells || ($total > 25 && count($cells) < 2)) {
                continue;
            }
            $pairs = array_sum(array_column($cells, 'qty'));
            $pay = $this->payFor($name, $pairs);
            $this->at($this->counters[0]);
            try {
                $p = Product::where('name', $name)->first();
                if (! $p) {
                    continue;
                }
                $res = app(ShoeProductController::class)->restock($this->req('POST', ['supplier_id' => $pay['supplier_id'], 'payment_method' => $pay['payment_method'], 'cells' => $cells]), $p->id);
                $body = json_decode($res->getContent(), true);
                if (! ($body['ok'] ?? false)) {
                    $this->oops('restock '.$name, new \RuntimeException($res->getContent()));
                    continue;
                }
                $this->stats['restocks']++;
                $this->afterStock($a, $cells);
                if ($pay['credit']) {
                    $this->openPayables[] = ['supplier' => $pay['supplier_id'], 'amount' => $pay['cost'], 'day' => Carbon::now()->toDateString()];
                }
            } catch (\Throwable $e) {
                $this->oops('restock '.$name, $e);
            }
            if (++$done >= 9) {
                break;
            }
        }
    }

    // ---------------------------------------------------------------- sales

    private function sell(Carbon $t, float $frac): void
    {
        $counter = mt_rand(1, 100) <= 55 ? $this->counters[0] : $this->counters[1];
        $nLines = $this->pick([1 => 78, 2 => 19, 3 => 3]);
        $lines = [];
        $tries = 0;
        while (count($lines) < $nLines && $tries++ < 12) {
            $name = $this->pickArticle($frac, $lines);
            if ($name === null) {
                break;
            }
            $a = &$this->art[$name];
            $cells = array_filter($a['stock'], fn ($q) => $q > 0);
            if (! $cells) {
                continue;
            }
            $w = $a['catName'] === 'Ladies' ? self::SIZE_W['L'] : ($a['catName'] === 'Gents' ? self::SIZE_W['G'] : null);
            $weights = [];
            foreach ($cells as $key => $q) {
                [, $size] = explode('|', $key);
                $weights[$key] = ($w ? ($w[$size] ?? .05) : 1) * (1 + min($q, 4) / 4);
            }
            $key = (string) $this->pick($weights);
            $qty = (mt_rand(1, 100) <= 90 || $a['catName'] === 'Baby') ? 1 : 2;
            $qty = min($qty, $a['stock'][$key]);
            $map = $a['map'][$key][$counter] ?? null;
            if (! $map) {
                continue;
            }
            $lines[$name.'#'.$key] = ['name' => $name, 'key' => $key, 'qty' => $qty, 'pid' => $map['pid'], 'vid' => $map['vid'], 'mrp' => $a['mrp'], 'cost' => $a['cost']];
        }
        if (! $lines) {
            return;
        }

        // bargaining: the customer pays a price per pair, the discount is what it is below the MRP
        $items = [];
        $gross = 0;
        foreach ($lines as $l) {
            $r = mt_rand(1, 100);
            if ($r <= 34 || $l['mrp'] < 300) {
                $per = $l['mrp'];
            } elseif ($r <= 78) {
                $per = (int) (round($l['mrp'] * (1 - $this->pick([5 => 30, 8 => 15, 10 => 35, 12 => 10, 15 => 10]) / 100) / 10) * 10);
            } else {
                $per = (int) (floor($l['mrp'] * (0.80 + mt_rand(0, 15) / 100) / 50) * 50);
            }
            $per = max((int) ceil($l['cost'] * 1.05), min($l['mrp'], $per));
            $disc = ($l['mrp'] - $per) * $l['qty'];
            $items[] = ['product_id' => $l['pid'], 'product_variant_id' => $l['vid'], 'qty' => $l['qty'], 'discount' => $disc];
            $gross += $per * $l['qty'];
        }
        $total = $gross;

        $customer = null;
        $due = 0.0;
        $r = mt_rand(1, 100);
        if ($r <= 15) {
            $customer = $this->customers[$counter][array_rand($this->customers[$counter])];
            if ($total >= 1500 && mt_rand(1, 100) <= 26) {
                $due = round($total * (0.3 + mt_rand(0, 40) / 100) / 50) * 50;
                $due = min($due, $total - 100);
            }
        }
        $paid = $total - $due;
        $pm = mt_rand(1, 100);
        if ($pm <= 8 && $paid >= 1000) {
            $a1 = round($paid * 0.5 / 10) * 10;
            $payments = [['method' => 'cash', 'amount' => $a1], ['method' => 'bkash', 'amount' => $paid - $a1]];
        } else {
            $payments = [['method' => $pm <= 58 ? 'cash' : ($pm <= 93 ? 'bkash' : 'nagad'), 'amount' => $paid]];
        }
        $data = ['items' => $items, 'payments' => $payments, 'client_uuid' => (string) Str::uuid()];
        if ($customer) {
            $data['customer_id'] = $customer->id;
        }

        $this->at($counter);
        try {
            $sale = PosController::performCheckout($data, $counter, $this->owner->id);
        } catch (\Throwable $e) {
            $this->oops('sale', $e);

            return;
        }
        foreach ($lines as $l) {
            $this->art[$l['name']]['stock'][$l['key']] -= $l['qty'];
        }
        $this->stats['sales']++;
        $this->stats['pairs'] += array_sum(array_column($lines, 'qty'));
        if ($due > 0 && $customer) {
            $this->openDues[] = ['customer' => $customer->id, 'counter' => $counter, 'due' => $due, 'day' => $t->toDateString()];
        }
        if (count($this->recent) < 400 || true) {
            $this->recent[] = ['sale' => $sale->id, 'counter' => $counter, 'day' => $t->toDateString(), 'lines' => array_values($lines), 'done' => false];
            if (count($this->recent) > 160) {
                array_shift($this->recent);
            }
        }
    }

    private function pickArticle(float $frac, array $already): ?string
    {
        $w = [];
        foreach ($this->art as $name => $a) {
            if (! $a['in'] || ($a['stop'] !== null && $frac > $a['stop']) || array_sum($a['stock']) < 1) {
                continue;
            }
            $seasonal = 1.0;
            $m = (int) Carbon::now()->month;
            if (str_contains($name, 'Boot')) {
                $seasonal = in_array($m, [11, 12, 1, 2], true) ? 2.0 : 0.25;
            } elseif (str_contains($name, 'Slide') || str_contains($name, 'Sandal') || str_contains($name, 'Kolhapuri')) {
                $seasonal = in_array($m, [11, 12, 1], true) ? 0.55 : 1.25;
            } elseif (str_contains($name, 'Bridal') || str_contains($name, 'Stiletto') || str_contains($name, 'Party')) {
                $seasonal = in_array($m, [11, 12], true) ? 1.8 : 0.8;
            }
            $w[$name] = max(0.05, $a['pop'] ** 1.6 * $seasonal * ($a['catName'] === 'Accessories' ? (count($already) ? 1.6 : 0.4) : 1));
        }

        return $w ? (string) $this->pick($w) : null;
    }

    // ---------------------------------------------------------------- returns, dues, payables

    private function maybeReturn(Carbon $day): void
    {
        if (mt_rand(1, 100) > 42 || ! $this->recent) {
            return;
        }
        $cand = array_keys(array_filter($this->recent, fn ($r) => ! $r['done'] && $r['day'] < $day->toDateString() && Carbon::parse($r['day'])->diffInDays($day) <= 6));
        if (! $cand) {
            return;
        }
        $ri = $cand[array_rand($cand)];
        $r = &$this->recent[$ri];
        $line = $r['lines'][0];
        if (str_contains($line['name'], 'Polish') || str_contains($line['name'], 'Lace')) {
            return;
        }
        $this->at($r['counter']);
        $sale = Sale::find($r['sale']);
        $item = $sale ? SaleItem::where('sale_id', $sale->id)->where('product_variant_id', $line['vid'])->first() : null;
        if (! $item) {
            return;
        }
        $exchange = mt_rand(1, 100) <= 62;
        try {
            if ($exchange) {
                // same article, another size of the same colour that is on the shelf
                $a = $this->art[$line['name']];
                [$color] = explode('|', $line['key']);
                $opts = [];
                foreach ($a['stock'] as $key => $q) {
                    if ($q > 0 && str_starts_with($key, $color.'|') && $key !== $line['key'] && isset($a['map'][$key][$r['counter']])) {
                        $opts[$key] = $a['map'][$key][$r['counter']];
                    }
                }
                if (! $opts) {
                    return;
                }
                $nk = array_rand($opts);
                $new = $opts[$nk];
                $res = app(ReturnController::class)->process($this->req('POST', [
                    'sale_id' => $sale->id, 'action' => 'exchange', 'reason' => 'সাইজ হয়নি',
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                    'new_items' => [['product_id' => $new['pid'], 'product_variant_id' => $new['vid'], 'qty' => 1]],
                    // the customer swaps like for like: the new pair goes out at the price the old one was bought at (the bargained price), so nothing is owed either way
                    'new_items_discount' => max(0, round($this->art[$line['name']]['mrp'] - ((float) $item->price * (float) $item->qty - (float) $item->discount) / max(1, (float) $item->qty), 2)),
                ]));
                $ok = $res->getStatusCode() < 300;
                if ($ok) {
                    $this->art[$line['name']]['stock'][$line['key']] = ($this->art[$line['name']]['stock'][$line['key']] ?? 0) + 1;
                    $this->art[$line['name']]['stock'][$nk]--;
                    $this->stats['exchanges']++;
                } else {
                    $this->oops('exchange', new \RuntimeException(Str::limit($res->getContent(), 140)));
                }
            } else {
                $res = app(ReturnController::class)->process($this->req('POST', [
                    'sale_id' => $sale->id, 'action' => 'refund', 'reason' => $this->pick(['পছন্দ হয়নি' => 3, 'ডিফেক্ট' => 1, 'সাইজ হয়নি' => 2]),
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                ]));
                if ($res->getStatusCode() < 300) {
                    $this->art[$line['name']]['stock'][$line['key']] = ($this->art[$line['name']]['stock'][$line['key']] ?? 0) + 1;
                    $this->stats['returns']++;
                } else {
                    $this->oops('refund', new \RuntimeException(Str::limit($res->getContent(), 140)));
                }
            }
            $r['done'] = true;
        } catch (\Throwable $e) {
            $this->oops($exchange ? 'exchange' : 'refund', $e);
            $r['done'] = true;
        }
    }

    private function collect(Carbon $day): void
    {
        foreach ($this->openDues as $i => $d) {
            $age = Carbon::parse($d['day'])->diffInDays($day);
            if ($age < 5 || mt_rand(1, 100) > 14) {
                continue;
            }
            $amount = min($d['due'], max(200, round($d['due'] * (mt_rand(1, 100) <= 70 ? 1 : 0.5) / 50) * 50));
            $this->at($d['counter']);
            try {
                $c = Customer::find($d['customer']);
                if (! $c || (float) $c->due <= 0) {
                    unset($this->openDues[$i]);
                    continue;
                }
                Carbon::setTestNow($day->copy()->setTime(mt_rand(11, 20), mt_rand(0, 59)));
                $amount = min($amount, (float) $c->due);
                app(PaymentController::class)->store($this->req('POST', ['amount' => $amount, 'method' => $this->pick(['cash' => 5, 'bkash' => 4, 'nagad' => 1]), 'client_uuid' => (string) Str::uuid()]), $c);
                $this->stats['collections']++;
                $left = $d['due'] - $amount;
                if ($left <= 1) {
                    unset($this->openDues[$i]);
                } else {
                    $this->openDues[$i]['due'] = $left;
                }
            } catch (\Throwable $e) {
                $this->oops('collect due', $e);
                unset($this->openDues[$i]);
            }
        }
    }

    private function payCredit(Carbon $day): void
    {
        foreach ($this->openPayables as $i => $p) {
            $age = Carbon::parse($p['day'])->diffInDays($day);
            if ($age < 12 || mt_rand(1, 100) > 9) {
                continue;
            }
            $this->at($this->counters[0]);
            try {
                $s = Supplier::find($p['supplier']);
                $amount = min($p['amount'], (float) ($s?->payable ?? 0));
                if ($amount < 1) {
                    unset($this->openPayables[$i]);
                    continue;
                }
                $method = mt_rand(1, 100) <= 55 ? 'cash' : 'bkash';
                $this->fund($this->counters[0], $method === 'cash' ? 'cash' : 'bank', $amount);
                Carbon::setTestNow($day->copy()->setTime(mt_rand(11, 18), mt_rand(0, 59)));
                $this->at($this->counters[0]);
                app(SupplierPaymentController::class)->store($this->req('POST', ['amount' => $amount, 'method' => $method]), $s);
                $this->stats['supplier_pay']++;
                unset($this->openPayables[$i]);
            } catch (\Throwable $e) {
                $this->oops('pay supplier', $e);
                unset($this->openPayables[$i]);
            }
        }
    }

    // ---------------------------------------------------------------- expenses

    private function monthlyExpenses(Carbon $day, bool $first): void
    {
        [$c1, $c2] = $this->counters;
        Carbon::setTestNow($day->copy()->setTime(10, 5));
        $this->expense($c1, 'Shop rent', 45000, 'bank', 'দোকান ভাড়া');
        $this->expense($c2, 'Shop rent', 28000, 'bank', 'দোকান ভাড়া');
        if (! $first) {
            Carbon::setTestNow($day->copy()->setTime(10, 40));
            $this->expense($c1, 'Salary', 22000, 'cash', 'সেলসম্যান বেতন');
            $this->expense($c1, 'Salary', 18000, 'cash', 'সেলসম্যান বেতন');
            $this->expense($c2, 'Salary', 20000, 'cash', 'সেলসম্যান বেতন');
            $this->expense($c1, 'Marketing', mt_rand(3000, 7000), 'bank', 'ফেসবুক বুস্ট');
            $this->expense($c1, 'Internet', 1200, 'bank', 'ইন্টারনেট বিল');
            $this->expense($c2, 'Packaging', mt_rand(1800, 3200), 'cash', 'শপিং ব্যাগ ও বক্স');
        }
    }

    private function expense(int $counter, string $category, float $amount, string $method, string $memo): void
    {
        $this->fund($counter, $method, $amount);
        $this->at($counter);
        try {
            $cat = ExpenseCategory::where('name_en', $category)->orWhere('name', $category)->first();
            $payload = ['memo' => $memo, 'amount' => $amount, 'method' => $method];
            $cat ? $payload['expense_category_id'] = $cat->id : $payload['new_category_name'] = $category;
            app(ExpenseController::class)->store($this->req('POST', $payload));
            $this->stats['expenses']++;
        } catch (\Throwable $e) {
            $this->oops('expense '.$category, $e);
        }
    }

    // ---------------------------------------------------------------- the report

    private function report(array $ids, float $secs): void
    {
        $this->newLine();
        $this->info(sprintf('✅ ডেমো ডেটা তৈরি — %.0f সেকেন্ড', $secs));
        foreach ($this->stats as $k => $v) {
            $this->line(sprintf('  %-14s %s', $k, number_format($v)));
        }
        foreach ($ids as $id) {
            $s = Shop::withoutGlobalScopes()->find($id);
            $this->line(sprintf('  #%d %-24s cash %s · bank %s · invoice_counter %s', $id, $s->name, number_format($s->cash_balance, 2), number_format($s->bank_balance, 2), $s->invoice_counter));
        }
        $neg = ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('stock', '<', 0)->count();
        $this->line('  negative-stock variants: '.$neg);
        if ($this->errors) {
            $this->newLine();
            $this->warn('সমস্যা ('.array_sum($this->errors).'):');
            arsort($this->errors);
            foreach (array_slice($this->errors, 0, 12, true) as $m => $n) {
                $this->line("  {$n}×  {$m}");
            }
        }
    }
}
