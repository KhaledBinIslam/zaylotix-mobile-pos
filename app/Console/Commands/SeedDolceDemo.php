<?php

namespace App\Console\Commands;

use App\Http\Controllers\App\CashTransactionController;
use App\Http\Controllers\App\ExpenseController;
use App\Http\Controllers\App\PaymentAccountController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\PosController;
use App\Http\Controllers\App\ProductVariantController;
use App\Http\Controllers\App\ReturnController;
use App\Http\Controllers\App\SalaryPaymentController;
use App\Http\Controllers\App\StockTransferController;
use App\Http\Controllers\App\SupplierPaymentController;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\Unit;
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
 * DOLCE demo history (2026-12-21): about six weeks of believable trading for the DOLCE account made by `shop:setup-dolce-demo`, so a prospective client opens a shop that has
 * "been running": goods bought from suppliers into the central warehouse (part on credit), sent to the two outlets with a delivery that the outlet then accepts, sold at the
 * counters every day (cash / bKash / Nagad, a little bargaining, named customers with some due that gets collected), weekly top-ups from the warehouse, a few exchanges and
 * refunds, rent / salaries / bills, and the owner putting cash in.
 *
 * Like the New Valance demo, NOTHING is written around the app: every row goes through the same controller a person's tap reaches (stock-in, stock transfer + accept,
 * POS checkout, returns, expenses, customer payments, supplier payments, cash in/out), only with the clock set to the day it "happened". So stock, cash, bank, dues, payables,
 * invoice numbers and the activity log all agree with each other.
 *
 * Safe by construction: it touches only the four shops of ONE DOLCE account (found by the owner's phone). With data already present it refuses unless --clear is given;
 * --clear removes the account's trading data first (never the shops, logins, features, categories or units) and sets the sample catalogue up again; --clear --wipe-only leaves
 * the shop completely empty, the way it is handed to the client.
 *
 *   php artisan shop:demo-dolce --dry-run
 *   php artisan shop:demo-dolce [--days=45] [--clear] [--wipe-only]
 */
class SeedDolceDemo extends Command
{
    protected $signature = 'shop:demo-dolce {--phone=01800000701 : the owner\'s login phone of the DOLCE account}
        {--days=45 : how many days of history}
        {--seed=20261221 : the random seed (same seed = same shop)}
        {--clear : wipe the account\'s trading data first and rebuild}
        {--wipe-only : with --clear: remove the demo data and stop (the shop is handed over empty)}
        {--dry-run : show what would happen, write nothing}';

    protected $description = 'DOLCE demo: ~6 weeks of warehouse purchases, outlet deliveries and counter sales through the real app code (clock set per day). --clear rebuilds.';

    /** tables that hold a shop's SETTINGS / identity, never wiped by --clear */
    private const KEEP = ['users', 'payment_accounts', 'shop_features', 'shop_backups', 'subscription_payments', 'payment_gateway_credentials', 'whatsapp_credentials', 'whatsapp_message_templates',
        'ambassador_commissions', 'ambassador_shop_assignments', 'product_categories', 'units', 'size_sets', 'expense_categories'];

    private const CUSTOMERS = [
        'সাদিয়া ইসলাম', 'নুসরাত জাহান', 'তানজিলা আক্তার', 'ফারজানা ইয়াসমিন', 'মাহফুজা খানম', 'রুমানা হক', 'শারমিন সুলতানা', 'জান্নাতুল ফেরদৌস',
        'সামিয়া রহমান', 'আয়েশা সিদ্দিকা', 'লাবিবা তাসনিম', 'নাজমা বেগম', 'রাফি আহমেদ', 'তাহমিদ হোসেন', 'ইমরান কবির', 'আরিফুল ইসলাম', 'সাকিব হাসান',
        'ফয়সাল চৌধুরী', 'মেহেদী হাসান', 'রাকিব উদ্দিন', 'নাহিদ সরকার', 'আবির দাস', 'শাহরিয়ার আলম', 'তৌহিদ খান',
    ];

    private int $mainId;

    private int $warehouseId;

    /** @var array<string,int> outlet key => shop id */
    private array $outlets = [];

    private User $owner;

    /** @var array<string,array> article code => definition + popularity */
    private array $art = [];

    /** @var array<string,int[]> shop id . ':' . code => product id (cache) */
    private array $pid = [];

    /** @var array<int,Supplier> */
    private array $suppliers = [];

    /** @var array<int,array> shop id => customers */
    private array $customers = [];

    private array $openDues = [];

    /** the people on the payroll: [place => [name, designation, monthly salary]] — place is head | warehouse | ladies | men */
    private const STAFF = [
        'head' => [['Mr. Farhan Chowdhury', 'General Manager', 65000], ['Shirin Akter', 'Accountant', 38000], ['Tanvir Hasan', 'Merchandiser', 30000]],
        'warehouse' => [['Abdul Karim', 'Store keeper', 20000], ['Jalal Uddin', 'Packer', 13000], ['Rubel Mia', 'Helper', 12000]],
        'ladies' => [['Nusrat Jahan', 'Outlet manager', 32000], ['Sumaiya Akter', 'Sales executive', 19000], ['Tania Rahman', 'Sales executive', 18000], ['Rima Begum', 'Sales executive', 17000], ['Mitu Das', 'Cashier', 20000]],
        'men' => [['Rafiqul Islam', 'Outlet manager', 30000], ['Sajib Hossain', 'Sales executive', 18000], ['Imran Khan', 'Sales executive', 17000], ['Ashik Ahmed', 'Cashier', 19000]],
    ];

    /** @var array<int, array<int, Employee>> shop id => its employees */
    private array $staff = [];

    private array $openPayables = [];

    private array $recent = [];

    private Carbon $startDay;

    /** the real clock, taken before the demo moves it: today's last sales stop five minutes short of it */
    private Carbon $realNow;

    private array $errors = [];

    private array $stats = ['purchases' => 0, 'transfers' => 0, 'accepted' => 0, 'sales' => 0, 'pieces' => 0, 'collections' => 0, 'returns' => 0, 'exchanges' => 0, 'expenses' => 0, 'supplier_pay' => 0, 'deposits' => 0];

    public function handle(): int
    {
        mt_srand((int) $this->option('seed'));
        config(['session.driver' => 'array']);

        $main = Shop::withoutGlobalScopes()->where('phone', (string) $this->option('phone'))->first();
        if (! $main) {
            $this->error('DOLCE শপ পাওয়া যায়নি — আগে shop:setup-dolce-demo চালান।');

            return self::FAILURE;
        }
        $this->mainId = $main->id;
        $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->get();
        $wh = $branches->firstWhere('is_warehouse', true);
        $this->warehouseId = (int) ($wh->id ?? 0);
        foreach (SetupDolceDemo::OUTLETS as $key => $o) {
            $this->outlets[$key] = (int) ($branches->firstWhere('name', $o['name'])->id ?? 0);
        }
        if (! $this->warehouseId || in_array(0, $this->outlets, true)) {
            $this->error('ওয়্যারহাউস বা আউটলেট নেই — আগে shop:setup-dolce-demo চালান।');

            return self::FAILURE;
        }
        $ids = array_merge([$main->id, $this->warehouseId], array_values($this->outlets));
        $this->owner = User::withoutGlobalScopes()->where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();

        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count();
        $stock = (float) ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->sum('stock');
        $days = max(5, (int) $this->option('days'));
        $start = Carbon::today()->subDays($days)->startOfDay();
        $this->line("শপ: {$main->name} (#{$main->id}) · ওয়্যারহাউস #{$this->warehouseId} · আউটলেট #".implode(' ও #', $this->outlets)." — এখন {$sales}টা বিক্রি, স্টক {$stock}।");
        $this->line('ইতিহাস: '.$start->toDateString().' থেকে আজ পর্যন্ত ('.($days + 1).' দিন), '.count(SetupDolceDemo::catalog()).'টা আর্টিকেল।');

        if (($sales > 0 || $stock > 0) && ! $this->option('clear')) {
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
            $this->info('✅ ডেমো ডেটা মুছে ফেলা হয়েছে — শপ এখন খালি (লগইন, লোগো, ফিচার থাকল), ক্লায়েন্টের নিজের পণ্য তোলার জন্য তৈরি।');

            return self::SUCCESS;
        }
        if ($this->option('clear')) {
            Artisan::call('shop:setup-dolce-demo');
            $this->line(trim(Artisan::output()) ? 'ক্যাটালগ আবার সাজানো হয়েছে।' : '');
        }

        Auth::guard('web')->setUser($this->owner);
        $t0 = microtime(true);
        $this->seed($start, $days);
        Carbon::setTestNow();
        Tenancy::clear();
        $this->report($ids, microtime(true) - $t0);

        return count($this->errors) > max(5, $this->stats['sales'] * 0.02) ? self::FAILURE : self::SUCCESS;
    }

    // ---------------------------------------------------------------- wipe

    private function wipe(array $ids): void
    {
        $this->warn('মুছছি: এই অ্যাকাউন্টের পণ্য, বিক্রি, স্টক, ক্যাশ, কাস্টমার, সাপ্লায়ার... (শপ, লগইন, ফিচার, ক্যাটাগরি ও ইউনিট থাকবে)');
        $own = [DB::connection()->getDatabaseName(), 'main', null];
        $tables = collect(Schema::getTables())->filter(fn ($t) => in_array($t['schema'] ?? null, $own, true))->pluck('name')
            ->filter(fn ($t) => Schema::hasColumn($t, 'shop_id'))->values()->all();
        if (count($tables) < 30 || in_array('shops', $tables, true)) {
            throw new \RuntimeException('unexpected table list ('.count($tables).') — nothing was deleted');
        }
        Schema::disableForeignKeyConstraints();
        DB::beginTransaction();
        try {
            foreach ($tables as $t) {
                if (! in_array($t, self::KEEP, true)) {
                    DB::table($t)->whereIn('shop_id', $ids)->delete();
                }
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

    // ---------------------------------------------------------------- helpers

    /** work "as" a shop: the tenant, and the owner's active branch, are both that shop */
    private function at(int $shopId): void
    {
        Tenancy::forgetShopCache();
        Tenancy::set($shopId);
        $this->owner->shop_id = $shopId;
        Auth::guard('web')->setUser($this->owner);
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

    private function cash(int $shopId, string $type, float $amount, string $note): void
    {
        $this->at($shopId);
        try {
            app(CashTransactionController::class)->store($this->req('POST', ['type' => $type, 'amount' => $amount, 'note' => $note]));
        } catch (\Throwable $e) {
            $this->oops('cash '.$type, $e);
        }
    }

    /** make sure the shop can pay $amount from cash/bank: the owner "puts cash in", exactly like in life */
    private function fund(int $shopId, string $method, float $amount): void
    {
        $shop = Shop::withoutGlobalScopes()->find($shopId);
        $have = (float) ($method === 'bank' ? $shop->bank_balance : $shop->cash_balance);
        if ($have >= $amount + 5000) {
            return;
        }
        $put = ceil(($amount - $have + 40000 + mt_rand(0, 60000)) / 10000) * 10000;
        $this->cash($shopId, 'deposit', $put, 'মালিক টাকা জমা দিলেন');
        if ($method === 'bank') {
            $this->cash($shopId, 'cash_to_bank', $put, 'ব্যাংকে জমা');
        }
        $this->stats['deposits']++;
    }

    /** the owner adds money to a branch's account, or moves bKash money to the bank account (feature payment_accounts) */
    private function accountEntry(int $shopId, string $method, int $nth, string $kind, float $amount, string $note): void
    {
        $this->at($shopId);
        $acc = \App\Models\PaymentAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where('method', $method)->orderBy('sort_order')->skip($nth)->first();
        if (! $acc) {
            return;
        }
        try {
            if ($kind === 'transfer') {
                $bank = \App\Models\PaymentAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where('method', 'bank')->orderBy('sort_order')->first();
                $have = (float) Shop::withoutGlobalScopes()->whereKey($shopId)->value('bank_balance');
                if ($bank && $have > $amount) {
                    app(PaymentAccountController::class)->transfer($this->req('POST', ['from_id' => $acc->id, 'to_id' => $bank->id, 'amount' => $amount, 'note' => $note]));
                }
            } else {
                app(PaymentAccountController::class)->entry($this->req('POST', ['kind' => $kind, 'amount' => $amount, 'note' => $note]), $acc->id);
            }
        } catch (\Throwable $e) {
            $this->oops('account '.$kind, $e);
        }
    }

    private function sweepCash(int $shopId): void
    {
        $cash = (float) Shop::withoutGlobalScopes()->whereKey($shopId)->value('cash_balance');
        if ($cash <= 150000) {
            return;
        }
        $excess = $cash - 90000;
        $this->cash($shopId, 'cash_to_bank', floor($excess * 0.5 / 1000) * 1000, 'ব্যাংকে জমা');
        $this->cash($shopId, 'withdraw', floor($excess * 0.35 / 1000) * 1000, 'মালিক নিলেন');
        // what piled up in the bank is the owner's too: he draws most of it out to run the business (the warehouse's bills)
        $bank = (float) Shop::withoutGlobalScopes()->whereKey($shopId)->value('bank_balance');
        if ($bank > 300000) {
            $take = floor(($bank - 200000) * 0.7 / 1000) * 1000;
            $this->cash($shopId, 'bank_to_cash', $take, 'ব্যাংক থেকে তোলা');
            $this->cash($shopId, 'withdraw', $take, 'মালিক নিলেন');
        }
    }

    private function productId(int $shopId, string $code): ?int
    {
        $k = $shopId.':'.$code;
        if (! array_key_exists($k, $this->pid)) {
            $this->pid[$k] = Product::withoutGlobalScopes()->where('shop_id', $shopId)->where('barcode', $code)->value('id');
        }

        return $this->pid[$k];
    }

    /** the variants of an article in one shop: id, size, colour, stock */
    private function cells(int $shopId, string $code)
    {
        $pid = $this->productId($shopId, $code);

        return $pid ? ProductVariant::withoutGlobalScopes()->where('shop_id', $shopId)->where('product_id', $pid)->get(['id', 'size', 'color', 'stock', 'barcode']) : collect();
    }

    // ---------------------------------------------------------------- the story

    private function seed(Carbon $start, int $days): void
    {
        $today = Carbon::today(); // read BEFORE any setTestNow below
        $this->realNow = Carbon::now();
        $this->startDay = $start->copy();
        foreach (SetupDolceDemo::catalog() as [$dept, $cat, , $code, $name, $brand, , $cost, $price, $sizes, $colours, $pop, $sup]) {
            $this->art[$code] = compact('dept', 'cat', 'code', 'name', 'brand', 'cost', 'price', 'sizes', 'colours', 'pop', 'sup');
        }

        Carbon::setTestNow($start->copy()->setTime(9, 30));
        $this->at($this->warehouseId);
        foreach (SetupDolceDemo::SUPPLIERS as $i => [$name]) {
            $this->suppliers[$i] = Supplier::where('name', $name)->first();
        }
        foreach ($this->outlets as $key => $oid) {
            $this->at($oid);
            $this->customers[$oid] = [];
            $names = array_slice(self::CUSTOMERS, $key === 'ladies' ? 0 : 12, 12);
            foreach ($names as $n) {
                $this->customers[$oid][] = Customer::create(['name' => $n, 'phone' => '01'.[7, 8, 9, 6][mt_rand(0, 3)].str_pad((string) mt_rand(1000000, 99999999), 8, '0'), 'due' => 0]);
            }
        }

        $this->hireStaff($start);

        // opening: the owner puts the starting capital into each place
        $this->cash($this->warehouseId, 'deposit', 3500000, 'শুরুর মূলধন');
        $this->cash($this->warehouseId, 'cash_to_bank', 1500000, 'ব্যাংকে রাখা');
        foreach ($this->outlets as $oid) {
            $this->cash($oid, 'deposit', 250000, 'শুরুর ফ্লোট');
            $this->cash($oid, 'cash_to_bank', 80000, 'ব্যাংকে জমা');
            $this->accountEntry($oid, 'bkash', 1, 'add', 30000, 'মালিকের জমা');
        }

        // day 0: the first big buy, then each outlet gets its share and accepts it the next morning
        $this->openingStock();
        $this->monthlyExpenses($start, true);

        $monthFactor = [1 => 1.0, 2 => 1.0, 3 => 1.1, 4 => 1.15, 5 => 1.1, 6 => .9, 7 => .85, 8 => .9, 9 => 1.0, 10 => 1.2, 11 => 1.25, 12 => 1.45];
        $dowBase = [0 => 10, 1 => 8, 2 => 8, 3 => 9, 4 => 12, 5 => 16, 6 => 13]; // Carbon: 0 Sunday … 5 Friday, 6 Saturday
        $hourW = [11 => 4, 12 => 7, 13 => 7, 14 => 6, 15 => 7, 16 => 10, 17 => 13, 18 => 14, 19 => 13, 20 => 9, 21 => 4];

        for ($d = 0; $d <= $days; $d++) {
            $day = $start->copy()->addDays($d);
            $frac = $days > 0 ? $d / $days : 1;

            // the morning after a delivery, the outlet checks it against the paper and accepts
            Carbon::setTestNow($day->copy()->setTime(10, mt_rand(0, 25)));
            $this->acceptAll();
            $this->markAttendance($day);

            if ($day->dayOfWeek === Carbon::MONDAY && $d > 1) {
                Carbon::setTestNow($day->copy()->setTime(10, mt_rand(30, 50)));
                $this->weeklyRestock();
            }
            if ($day->day === 1 && $d > 0) {
                $this->monthlyExpenses($day, false);
            }
            if ($day->day === 8) {
                Carbon::setTestNow($day->copy()->setTime(11, 10));
                $this->expense($this->outlets['ladies'], 'Electricity', mt_rand(7200, 11800), 'cash', 'বিদ্যুৎ বিল');
                $this->expense($this->outlets['men'], 'Electricity', mt_rand(5200, 8800), 'cash', 'বিদ্যুৎ বিল');
            }
            if ($day->dayOfWeek === Carbon::SATURDAY) {
                Carbon::setTestNow($day->copy()->setTime(11, 30));
                foreach ($this->outlets as $oid) {
                    $this->expense($oid, 'Tea & snacks', mt_rand(500, 1500), 'cash', 'চা-নাস্তা');
                }
            }
            if ($day->day === 10 || $day->day === 25) {
                Carbon::setTestNow($day->copy()->setTime(18, 40));
                foreach ($this->outlets as $oid) {
                    $this->sweepCash($oid);
                    $this->accountEntry($oid, 'bkash', 0, 'transfer', 40000, 'বিকাশ থেকে ব্যাংকে');
                }
            }

            foreach ($this->outlets as $key => $oid) {
                $deptMul = $key === 'ladies' ? 1.15 : 0.9;
                $n = (int) round($dowBase[$day->dayOfWeek] * $deptMul * ($monthFactor[$day->month] ?? 1) * (0.75 + mt_rand(0, 50) / 100) * (0.75 + 0.25 * min(1, $d / 7)));
                $times = [];
                for ($i = 0; $i < $n; $i++) {
                    $times[] = $day->copy()->setTime((int) $this->pick($hourW), mt_rand(0, 59), mt_rand(0, 59));
                }
                usort($times, fn ($x, $y) => $x <=> $y);
                if ($day->isSameDay($today)) {
                    $limit = $this->realNow->copy()->subMinutes(5);
                    $times = array_values(array_filter($times, fn ($t) => $t < $limit));
                }
                foreach ($times as $t) {
                    Carbon::setTestNow($t);
                    $this->sell($key, $oid, $t, $day);
                }
            }

            Carbon::setTestNow($day->copy()->setTime(mt_rand(12, 19), mt_rand(0, 59)));
            $this->maybeReturn($day);
            $this->collect($day);
            $this->payCredit($day);

            if (($d + 1) % 15 === 0) {
                $this->line('  … '.($d + 1).'/'.($days + 1).' দিন, '.$this->stats['sales'].'টা বিক্রি');
            }
        }
        // anything still on the road lands (today's delivery is accepted tomorrow in real life, but a demo opens clean)
        Carbon::setTestNow($this->realNow);
        $this->acceptAll();
    }

    // ---------------------------------------------------------------- stock: buy, send, accept

    private function openingStock(): void
    {
        Carbon::setTestNow($this->startDay->copy()->setTime(10, 15));
        foreach ($this->art as $code => $a) {
            $per = [];
            foreach ($a['colours'] as $colour) {
                foreach ($a['sizes'] as $size) {
                    $per[SetupDolceDemo::variantBarcode($code, $colour, $size)] = max(2, (int) round(1.2 + $a['pop'] * 0.45 + mt_rand(0, 2)));
                }
            }
            $this->purchase($code, $per);
        }
        // send the outlets their share: about 60% of every variant, the rest stays in the warehouse for top-ups
        Carbon::setTestNow($this->startDay->copy()->setTime(15, 20));
        foreach ($this->art as $code => $a) {
            $oid = $this->outlets[$a['dept'] === 'women' ? 'ladies' : 'men'];
            $lines = [];
            foreach ($this->cells($this->warehouseId, $code) as $v) {
                $q = (int) floor($v->stock * 0.6);
                if ($q >= 1) {
                    $lines[] = ['product_variant_id' => $v->id, 'qty' => $q];
                }
            }
            $this->transfer($code, $oid, $lines);
        }
    }

    /** buy variants into the warehouse (real stock-in): part on credit, the rest paid from cash or bank */
    private function purchase(string $code, array $perBarcode): void
    {
        $a = $this->art[$code];
        $this->at($this->warehouseId);
        $supplier = $this->suppliers[$a['sup'] - 1] ?? null;
        foreach ($this->cells($this->warehouseId, $code) as $v) {
            $qty = $perBarcode[$v->barcode] ?? 0;
            if ($qty < 1) {
                continue;
            }
            $r = mt_rand(1, 100);
            $method = $r <= 55 ? 'credit' : ($r <= 80 ? 'bank' : 'cash');
            $amount = $qty * $a['cost'];
            if ($method !== 'credit') {
                $this->fund($this->warehouseId, $method === 'bank' ? 'bank' : 'cash', $amount);
                $this->at($this->warehouseId);
            }
            try {
                app(ProductVariantController::class)->stockIn(
                    $this->req('POST', ['qty' => $qty, 'cost' => $a['cost'], 'supplier_id' => $supplier?->id, 'payment_method' => $method]),
                    ProductVariant::withoutGlobalScopes()->find($v->id)
                );
                $this->stats['purchases']++;
                if ($method === 'credit' && $supplier) {
                    $this->openPayables[] = ['supplier' => $supplier->id, 'amount' => $amount, 'day' => Carbon::now()->toDateString()];
                }
            } catch (\Throwable $e) {
                $this->oops('stock-in', $e);
            }
        }
    }

    /** one transfer = one article, one line per variant; pending until the outlet accepts */
    private function transfer(string $code, int $toShop, array $lines): void
    {
        if (! $lines) {
            return;
        }
        $this->at($this->warehouseId);
        try {
            app(StockTransferController::class)->store($this->req('POST', ['to_shop_id' => $toShop, 'product_id' => $this->productId($this->warehouseId, $code), 'lines' => $lines]));
            $this->stats['transfers'] += count($lines);
        } catch (\Throwable $e) {
            $this->oops('transfer', $e);
        }
    }

    /** the outlets accept every pending delivery */
    private function acceptAll(): void
    {
        foreach ($this->outlets as $oid) {
            $pending = StockTransfer::withoutGlobalScopes()->where('to_shop_id', $oid)->where('status', 'pending')->orderBy('id')->pluck('id')->all();
            if (! $pending) {
                continue;
            }
            $this->at($oid);
            foreach ($pending as $tid) {
                try {
                    app(StockTransferController::class)->accept($tid);
                    $this->stats['accepted']++;
                } catch (\Throwable $e) {
                    $this->oops('accept', $e);
                }
            }
            $this->tidyOutlet($oid);
        }
    }

    /** a transfer creates the outlet's article without a category/unit: give it the warehouse's, exactly what the owner would tick on the edit screen */
    private function tidyOutlet(int $oid): void
    {
        $unit = Unit::withoutGlobalScopes()->where('shop_id', $oid)->where('name', 'পিস')->value('id');
        $products = Product::withoutGlobalScopes()->where('shop_id', $oid)->whereNull('category_id')->get();
        foreach ($products as $p) {
            $src = Product::withoutGlobalScopes()->where('shop_id', $this->warehouseId)->where('barcode', $p->barcode)->first();
            if (! $src) {
                continue;
            }
            $catName = ProductCategory::withoutGlobalScopes()->where('id', $src->category_id)->value('name');
            $cat = ProductCategory::withoutGlobalScopes()->firstOrCreate(['shop_id' => $oid, 'name' => $catName], ['name_en' => $catName, 'emoji' => ProductCategory::withoutGlobalScopes()->where('id', $src->category_id)->value('emoji')]);
            Product::withoutGlobalScopes()->whereKey($p->id)->update([
                'category_id' => $cat->id, 'unit_id' => $unit, 'company' => $src->company, 'wholesale_price' => $src->wholesale_price, 'wholesale_moq' => $src->wholesale_moq, 'reorder_point' => $src->reorder_point,
            ]);
        }
    }

    /** Mondays: top the outlets up from the warehouse where a popular size ran out, buy again where the warehouse itself ran low */
    private function weeklyRestock(): void
    {
        // 1) the warehouse buys back what is thin
        foreach ($this->art as $code => $a) {
            $per = [];
            foreach ($this->cells($this->warehouseId, $code) as $v) {
                if ($v->stock <= 1 && mt_rand(1, 10) <= $a['pop'] - 1) {
                    $per[$v->barcode] = mt_rand(4, 8);
                }
            }
            if ($per) {
                $this->purchase($code, $per);
            }
        }
        // 2) the outlets ask for what they sold out of (2-4 pieces per size)
        Carbon::setTestNow(Carbon::now()->addHours(4));
        foreach ($this->art as $code => $a) {
            $oid = $this->outlets[$a['dept'] === 'women' ? 'ladies' : 'men'];
            $mine = $this->cells($oid, $code)->keyBy('barcode');
            $lines = [];
            foreach ($this->cells($this->warehouseId, $code) as $v) {
                $have = $mine[$v->barcode]->stock ?? 0;
                if ($have <= 1 && $v->stock >= 2 && mt_rand(1, 10) <= 8) {
                    $lines[] = ['product_variant_id' => $v->id, 'qty' => min((int) $v->stock, mt_rand(2, 4))];
                }
            }
            $this->transfer($code, $oid, $lines);
        }
    }

    // ---------------------------------------------------------------- sales

    private function sell(string $key, int $oid, Carbon $t, Carbon $day): void
    {
        $dept = $key === 'ladies' ? 'women' : 'men';
        $nLines = $this->pick([1 => 70, 2 => 22, 3 => 8]);
        $lines = [];
        $tries = 0;
        while (count($lines) < $nLines && $tries++ < 14) {
            $code = $this->pickArticle($dept, $day);
            if (isset($lines[$code])) {
                continue;
            }
            $a = $this->art[$code];
            $cells = $this->cells($oid, $code)->filter(fn ($v) => $v->stock > 0);
            if ($cells->isEmpty()) {
                continue;
            }
            $weights = [];
            foreach ($cells as $v) {
                $weights[$v->id] = 1 + min((float) $v->stock, 4) / 4;
            }
            $vid = (int) $this->pick($weights);
            $qty = mt_rand(1, 100) <= 90 ? 1 : 2;
            $cell = $cells->firstWhere('id', $vid);
            $qty = (int) min($qty, $cell->stock);
            $lines[$code] = ['code' => $code, 'pid' => $this->productId($oid, $code), 'vid' => $vid, 'qty' => $qty, 'mrp' => $a['price'], 'cost' => $a['cost']];
        }
        if (! $lines) {
            return;
        }

        $items = [];
        $total = 0;
        foreach ($lines as $l) {
            $r = mt_rand(1, 100);
            if ($r <= 52 || $l['mrp'] < 500) {
                $per = $l['mrp'];
            } elseif ($r <= 90) {
                $per = (int) (round($l['mrp'] * (1 - $this->pick([5 => 35, 10 => 40, 15 => 15, 20 => 10]) / 100) / 10) * 10);
            } else {
                $per = (int) (floor($l['mrp'] * (0.8 + mt_rand(0, 12) / 100) / 50) * 50);
            }
            $per = max((int) ceil($l['cost'] * 1.08), min($l['mrp'], $per));
            $items[] = ['product_id' => $l['pid'], 'product_variant_id' => $l['vid'], 'qty' => $l['qty'], 'discount' => ($l['mrp'] - $per) * $l['qty']];
            $total += $per * $l['qty'];
        }

        // the shop's own rule (feature discount_limit): a cashier may give up to CASHIER_DISCOUNT_MAX %, a manager up to MANAGER_DISCOUNT_MAX % of the bill
        $gross = 0;
        $given = 0;
        foreach ($items as $i => $it) {
            $gross += ($lines[array_keys($lines)[$i]]['mrp']) * $it['qty'];
            $given += $it['discount'];
        }
        if ($gross > 0 && $given / $gross * 100 > SetupDolceDemo::MANAGER_DISCOUNT_MAX) {
            $scale = (SetupDolceDemo::MANAGER_DISCOUNT_MAX - 0.5) / 100 * $gross / $given;
            $given = 0;
            foreach ($items as $i => $it) {
                $items[$i]['discount'] = floor($it['discount'] * $scale);
                $given += $items[$i]['discount'];
            }
            $total = $gross - $given;
        }
        $byManager = $gross > 0 && $given / $gross * 100 > SetupDolceDemo::CASHIER_DISCOUNT_MAX;

        $customer = null;
        $due = 0.0;
        if (mt_rand(1, 100) <= 28) {
            $customer = $this->customers[$oid][array_rand($this->customers[$oid])];
            // DOLCE does not sell on credit (switch no_due_sales): every bill is paid in full, $due stays 0
        }
        $paid = $total - $due;
        $pm = mt_rand(1, 100);
        if ($pm <= 8 && $paid >= 2000) {
            $a1 = round($paid * 0.5 / 10) * 10;
            $payments = [['method' => 'cash', 'amount' => $a1], ['method' => 'bkash', 'amount' => $paid - $a1]];
        } else {
            $payments = [['method' => $pm <= 50 ? 'cash' : ($pm <= 88 ? 'bkash' : 'nagad'), 'amount' => $paid]];
        }
        // a branch with two bKash numbers: the cashier says which one the customer paid into
        $payments = array_map(function ($p) use ($oid) {
            $ids = \App\Models\PaymentAccount::withoutGlobalScopes()->where('shop_id', $oid)->where('method', $p['method'])->where('is_active', true)->pluck('id')->all();
            if (count($ids) > 1) {
                $p['payment_account_id'] = $ids[mt_rand(1, 100) <= 70 ? 0 : 1];
            }

            return $p;
        }, $payments);
        $data = ['items' => $items, 'payments' => $payments, 'client_uuid' => (string) Str::uuid()];
        if ($customer) {
            $data['customer_id'] = $customer->id;
        }

        $this->at($oid);
        $cashier = User::withoutGlobalScopes()->where('shop_id', $oid)->where('role', 'staff')->where('permissions', 'like', '%"pos"%')
            ->where('permissions', $byManager ? 'like' : 'not like', '%"stock"%')->orderByDesc('id')->value('id') ?? $this->owner->id;
        try {
            $sale = PosController::performCheckout($data, $oid, $cashier);
        } catch (\Throwable $e) {
            $this->oops('sale', $e);

            return;
        }
        $this->stats['sales']++;
        $this->stats['pieces'] += array_sum(array_column($lines, 'qty'));
        if ($due > 0 && $customer) {
            $this->openDues[] = ['customer' => $customer->id, 'shop' => $oid, 'due' => $due, 'day' => $t->toDateString()];
        }
        $this->recent[] = ['sale' => $sale->id, 'shop' => $oid, 'day' => $t->toDateString(), 'lines' => array_values($lines), 'done' => false];
        if (count($this->recent) > 120) {
            array_shift($this->recent);
        }
    }

    /** popular articles sell more; winter wear is the December star */
    private function pickArticle(string $dept, Carbon $day): string
    {
        $w = [];
        foreach ($this->art as $code => $a) {
            if ($a['dept'] !== $dept) {
                continue;
            }
            $x = $a['pop'] ** 1.6;
            if (in_array($a['cat'], ['Winter Wear', 'Sweatshirts & Jackets'], true)) {
                $x *= in_array($day->month, [11, 12, 1, 2], true) ? 1.8 : 0.4;
            }
            $w[$code] = $x;
        }

        return (string) $this->pick($w);
    }

    private function maybeReturn(Carbon $day): void
    {
        if (mt_rand(1, 100) > 38 || ! $this->recent) {
            return;
        }
        $cand = array_keys(array_filter($this->recent, fn ($r) => ! $r['done'] && $r['day'] < $day->toDateString() && Carbon::parse($r['day'])->diffInDays($day) <= 6));
        if (! $cand) {
            return;
        }
        $ri = $cand[array_rand($cand)];
        $r = &$this->recent[$ri];
        $line = $r['lines'][0];
        $r['done'] = true;
        $this->at($r['shop']);
        $sale = Sale::find($r['sale']);
        $item = $sale ? SaleItem::where('sale_id', $sale->id)->where('product_variant_id', $line['vid'])->first() : null;
        if (! $item) {
            return;
        }
        $exchange = mt_rand(1, 100) <= 65;
        try {
            if ($exchange) {
                $old = ProductVariant::withoutGlobalScopes()->find($line['vid']);
                $new = $this->cells($r['shop'], $line['code'])->first(fn ($v) => $v->stock > 0 && $v->color === $old->color && $v->id !== $old->id);
                if (! $new) {
                    return;
                }
                $res = app(ReturnController::class)->process($this->req('POST', [
                    'sale_id' => $sale->id, 'action' => 'exchange', 'reason' => 'সাইজ হয়নি',
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                    'new_items' => [['product_id' => $line['pid'], 'product_variant_id' => $new->id, 'qty' => 1]],
                    'new_items_discount' => max(0, round($line['mrp'] - ((float) $item->price * (float) $item->qty - (float) $item->discount) / max(1, (float) $item->qty), 2)),
                ]));
                $res->getStatusCode() < 300 ? $this->stats['exchanges']++ : $this->oops('exchange', new \RuntimeException(Str::limit($res->getContent(), 140)));
            } else {
                $res = app(ReturnController::class)->process($this->req('POST', [
                    'sale_id' => $sale->id, 'action' => 'refund', 'reason' => $this->pick(['পছন্দ হয়নি' => 3, 'ডিফেক্ট' => 1, 'সাইজ হয়নি' => 2]),
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                ]));
                $res->getStatusCode() < 300 ? $this->stats['returns']++ : $this->oops('refund', new \RuntimeException(Str::limit($res->getContent(), 140)));
            }
        } catch (\Throwable $e) {
            $this->oops($exchange ? 'exchange' : 'refund', $e);
        }
    }

    // ---------------------------------------------------------------- money in and out

    private function collect(Carbon $day): void
    {
        foreach ($this->openDues as $i => $d) {
            if (Carbon::parse($d['day'])->diffInDays($day) < 4 || mt_rand(1, 100) > 16) {
                continue;
            }
            $this->at($d['shop']);
            try {
                $c = Customer::find($d['customer']);
                if (! $c || (float) $c->due <= 0) {
                    unset($this->openDues[$i]);
                    continue;
                }
                Carbon::setTestNow($day->copy()->setTime(mt_rand(12, 20), mt_rand(0, 59)));
                $amount = min((float) $c->due, max(300, round($d['due'] * (mt_rand(1, 100) <= 70 ? 1 : 0.5) / 50) * 50));
                app(PaymentController::class)->store($this->req('POST', ['amount' => $amount, 'method' => $this->pick(['cash' => 5, 'bkash' => 4, 'nagad' => 1]), 'client_uuid' => (string) Str::uuid()]), $c);
                $this->stats['collections']++;
                $left = $d['due'] - $amount;
                $left <= 1 ? $this->openDues = array_diff_key($this->openDues, [$i => 1]) : $this->openDues[$i]['due'] = $left;
            } catch (\Throwable $e) {
                $this->oops('collect due', $e);
                unset($this->openDues[$i]);
            }
        }
    }

    private function payCredit(Carbon $day): void
    {
        foreach ($this->openPayables as $i => $p) {
            if (Carbon::parse($p['day'])->diffInDays($day) < 14 || mt_rand(1, 100) > 7) {
                continue;
            }
            try {
                $s = Supplier::withoutGlobalScopes()->find($p['supplier']);
                $amount = min($p['amount'], (float) ($s?->payable ?? 0));
                unset($this->openPayables[$i]);
                if ($amount < 1) {
                    continue;
                }
                $method = mt_rand(1, 100) <= 55 ? 'cash' : 'bkash';
                $this->fund($this->warehouseId, $method === 'cash' ? 'cash' : 'bank', $amount);
                Carbon::setTestNow($day->copy()->setTime(mt_rand(11, 18), mt_rand(0, 59)));
                $this->at($this->warehouseId);
                app(SupplierPaymentController::class)->store($this->req('POST', ['amount' => $amount, 'method' => $method]), Supplier::find($p['supplier']));
                $this->stats['supplier_pay']++;
            } catch (\Throwable $e) {
                $this->oops('pay supplier', $e);
            }
        }
    }

    private function monthlyExpenses(Carbon $day, bool $first): void
    {
        $l = $this->outlets['ladies'];
        $m = $this->outlets['men'];
        $w = $this->warehouseId;
        Carbon::setTestNow($day->copy()->setTime(10, 5));
        $this->expense($l, 'Shop rent', 90000, 'bank', 'দোকান ভাড়া (২৫৬ ও ২৭১)');
        $this->expense($m, 'Shop rent', 52000, 'bank', 'দোকান ভাড়া (২২২)');
        $this->expense($w, 'Shop rent', 38000, 'bank', 'গুদাম ভাড়া');
        if (! $first) {
            Carbon::setTestNow($day->copy()->setTime(10, 40));
            $this->payroll($day); // last month's salaries, paid through the HR screen's own controller (attendance deductions included)
            $this->expense($l, 'Marketing', mt_rand(5000, 9000), 'bank', 'ফেসবুক ও ইনস্টাগ্রাম বুস্ট');
            $this->expense($m, 'Marketing', mt_rand(3000, 6000), 'bank', 'ফেসবুক বুস্ট');
            $this->expense($w, 'Transport', mt_rand(3500, 7500), 'cash', 'মাল আনা-নেওয়ার ভাড়া');
        }
    }

    /** the staff of each place, hired a couple of months before the history starts */
    private function hireStaff(Carbon $start): void
    {
        $places = ['head' => $this->mainId, 'warehouse' => $this->warehouseId] + $this->outlets;
        foreach (self::STAFF as $place => $people) {
            $sid = $places[$place] ?? null;
            if (! $sid) {
                continue;
            }
            foreach ($people as $i => [$name, $designation, $salary]) {
                $this->staff[$sid][] = Employee::withoutGlobalScopes()->create([
                    'shop_id' => $sid, 'name' => $name, 'phone' => '019'.str_pad((string) (10000000 + crc32($name) % 89999999), 8, '0', STR_PAD_LEFT), 'designation' => $designation,
                    'salary_type' => 'monthly', 'basic_salary' => $salary, 'joining_date' => $start->copy()->subDays(60 + $i * 17)->toDateString(), 'status' => 'active',
                ]);
            }
        }
    }

    /** one mark per person per working day (Friday is the weekly off); a fixed hash, not the random stream, so the sales story stays what it was */
    private function markAttendance(Carbon $day): void
    {
        if ($day->dayOfWeek === Carbon::FRIDAY) {
            return;
        }
        foreach ($this->staff as $sid => $people) {
            foreach ($people as $e) {
                $r = crc32($e->id.'|'.$day->toDateString()) % 100;
                $status = $r < 90 ? 'present' : ($r < 94 ? 'half_day' : ($r < 97 ? 'leave' : 'absent'));
                Attendance::withoutGlobalScopes()->create(['shop_id' => $sid, 'employee_id' => $e->id, 'date' => $day->toDateString(), 'status' => $status]);
            }
        }
    }

    /** pay every employee for the month before $day, exactly as the Payroll screen suggests (basic minus the attendance deduction) */
    private function payroll(Carbon $day): void
    {
        $month = $day->copy()->subMonthNoOverflow()->format('Y-m');
        foreach ($this->staff as $sid => $people) {
            $this->at($sid);
            foreach ($people as $e) {
                try {
                    $net = \App\Support\Payroll::preview($e->fresh(), $month)['suggested_net'];
                    $this->fund($sid, 'cash', $net);
                    $this->at($sid);
                    app(SalaryPaymentController::class)->store($this->req('POST', ['month' => $month, 'net_paid' => $net, 'method' => 'cash']), $e);
                    $this->stats['expenses']++;
                } catch (\Throwable $ex) {
                    $this->oops('salary '.$e->name, $ex);
                }
            }
        }
    }

    private function expense(int $shopId, string $category, float $amount, string $method, string $memo): void
    {
        $this->fund($shopId, $method, $amount);
        $this->at($shopId);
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
            $stock = (float) ProductVariant::withoutGlobalScopes()->where('shop_id', $id)->sum('stock');
            $this->line(sprintf('  #%d %-28s cash %s · bank %s · stock %s pcs', $id, $s->name, number_format($s->cash_balance), number_format($s->bank_balance), number_format($stock)));
        }
        $this->line('  negative-stock variants: '.ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('stock', '<', 0)->count());
        $this->line('  pending transfers: '.StockTransfer::withoutGlobalScopes()->whereIn('to_shop_id', $ids)->where('status', 'pending')->count());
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
