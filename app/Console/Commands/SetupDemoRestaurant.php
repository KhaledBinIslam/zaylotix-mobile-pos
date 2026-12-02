<?php

namespace App\Console\Commands;

use App\Models\BusinessType;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RestaurantTable;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Support\ShopProvisioner;
use App\Support\Tenancy;
use Carbon\Carbon;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-shot, idempotent DEMO restaurant for prospects: a full menu, 12 tables with QR ordering, a kitchen screen with a live
 * customer (QR) order, staff, suppliers, and SIX MONTHS of daily bills and expenses so the Reports, Accounts and Daily Khata
 * pages are full. It is a demo account (account_type 'demo'): never touches any other shop.
 *
 * History is written straight to the tables in bulk (about 7,000 bills) with the same columns the checkout writes: every
 * bill's profit is its price minus the cost snapshot of its lines, so the figures reconcile exactly. Deterministic (seeded),
 * so a re-run builds the same history. Safe to re-run: the shop is looked up by phone; history is only built when the shop
 * has none, or when --rebuild-history is given (that deletes THIS demo shop's bills and expenses first).
 */
class SetupDemoRestaurant extends Command
{
    protected $signature = 'shop:setup-demo-restaurant {--password=123456} {--months=6} {--rebuild-history} {--dry-run}';

    protected $description = 'Demo restaurant: menu, tables + QR ordering, kitchen screen, 6 months of bills and expenses.';

    private const PHONE = '01800000501';

    private const NAME = 'স্পাইস গার্ডেন রেস্টুরেন্ট';

    private const FEATURES = [
        'memo_whatsapp', 'memo_print', 'restaurant_tables', 'purchases', 'damages', 'low_stock_alerts', 'accounts', 'expenses',
        'reports', 'export', 'cashier_management', 'activity_log', 'suppliers', 'returns', 'stock_count', 'hr_payroll',
    ];

    /** category (name_en) => [name_bn, emoji] for the extra categories this menu needs beyond the six the business type seeds */
    private const EXTRA_CATEGORIES = [
        'Biryani & Polao' => ['বিরিয়ানি ও পোলাও', '🍚'],
        'Chinese' => ['চাইনিজ', '🥡'],
        'Breakfast' => ['নাস্তা', '🥞'],
    ];

    /** [bn, en, emoji, category name_en, price, stock_mode(u=untracked,t=tracked,g=toggle), start stock, popularity weight] — cost is ~44% of price. */
    private const MENU = [
        ['কাচ্চি বিরিয়ানি', 'Kacchi Biryani', '🍛', 'Biryani & Polao', 380, 'g', 1, 14],
        ['চিকেন বিরিয়ানি', 'Chicken Biryani', '🍛', 'Biryani & Polao', 220, 'u', 0, 16],
        ['মোরগ পোলাও', 'Morog Polao', '🍚', 'Biryani & Polao', 260, 'u', 0, 8],
        ['তেহারি', 'Tehari', '🍚', 'Biryani & Polao', 200, 'u', 0, 9],
        ['খিচুড়ি', 'Khichuri', '🍲', 'Rice & Curry', 120, 'u', 0, 7],
        ['প্লেইন রাইস', 'Plain Rice', '🍚', 'Rice & Curry', 40, 'u', 0, 14],
        ['বিফ ভুনা', 'Beef Bhuna', '🥘', 'Rice & Curry', 240, 'u', 0, 10],
        ['চিকেন রেজালা', 'Chicken Rezala', '🍗', 'Rice & Curry', 210, 'u', 0, 8],
        ['ইলিশ ভাজা', 'Hilsa Fry', '🐟', 'Rice & Curry', 320, 'g', 1, 6],
        ['রুই মাছ কারি', 'Rui Fish Curry', '🐟', 'Rice & Curry', 180, 'u', 0, 5],
        ['ডাল', 'Dal', '🥣', 'Rice & Curry', 60, 'u', 0, 9],
        ['সবজি ভাজি', 'Mixed Veg', '🥦', 'Rice & Curry', 80, 'u', 0, 5],
        ['বিফ কাবাব', 'Beef Kabab', '🍢', 'Kebab/Grill', 190, 'g', 1, 9],
        ['চিকেন গ্রিল (হাফ)', 'Chicken Grill Half', '🍗', 'Kebab/Grill', 260, 'g', 1, 8],
        ['চিকেন টিক্কা', 'Chicken Tikka', '🍢', 'Kebab/Grill', 220, 'g', 1, 8],
        ['শিক কাবাব', 'Seekh Kabab', '🍢', 'Kebab/Grill', 160, 'g', 1, 7],
        ['তন্দুরি রুটি', 'Tandoori Roti', '🫓', 'Kebab/Grill', 25, 'u', 0, 18],
        ['নান রুটি', 'Naan', '🫓', 'Kebab/Grill', 35, 'u', 0, 14],
        ['চিকেন বার্গার', 'Chicken Burger', '🍔', 'Fast Food', 160, 'u', 0, 9],
        ['বিফ বার্গার', 'Beef Burger', '🍔', 'Fast Food', 190, 'u', 0, 7],
        ['ফ্রেঞ্চ ফ্রাই', 'French Fries', '🍟', 'Fast Food', 110, 'u', 0, 10],
        ['চিকেন নাগেটস', 'Chicken Nuggets', '🍗', 'Fast Food', 150, 'u', 0, 6],
        ['পিজা (৮")', 'Pizza 8 inch', '🍕', 'Fast Food', 420, 'u', 0, 5],
        ['চিকেন শর্মা', 'Chicken Shawarma', '🌯', 'Fast Food', 130, 'u', 0, 9],
        ['চাউমিন', 'Chowmein', '🍜', 'Chinese', 170, 'u', 0, 8],
        ['চিকেন ফ্রাইড রাইস', 'Chicken Fried Rice', '🍛', 'Chinese', 190, 'u', 0, 8],
        ['থাই সুপ', 'Thai Soup', '🍲', 'Chinese', 150, 'u', 0, 6],
        ['চিলি চিকেন', 'Chilli Chicken', '🌶', 'Chinese', 230, 'u', 0, 6],
        ['পরোটা-ডিম', 'Porota & Egg', '🥞', 'Breakfast', 70, 'u', 0, 6],
        ['হালুয়া-রুটি', 'Halua Ruti', '🥞', 'Breakfast', 60, 'u', 0, 4],
        ['ভুনা খিচুড়ি নাস্তা', 'Breakfast Khichuri', '🍲', 'Breakfast', 90, 'u', 0, 3],
        ['কোল্ড ড্রিংকস (৫০০ মি.লি.)', 'Cold Drink 500ml', '🥤', 'Drinks', 45, 't', 240, 20],
        ['মিনারেল ওয়াটার', 'Mineral Water', '💧', 'Drinks', 25, 't', 300, 18],
        ['বোরহানি', 'Borhani', '🥛', 'Drinks', 40, 'u', 0, 10],
        ['লাচ্ছি', 'Lassi', '🥛', 'Drinks', 90, 'u', 0, 8],
        ['ফ্রেশ লেমনেড', 'Fresh Lemonade', '🍋', 'Drinks', 70, 'u', 0, 9],
        ['চা', 'Tea', '☕', 'Drinks', 25, 'u', 0, 16],
        ['কফি', 'Coffee', '☕', 'Drinks', 80, 'u', 0, 6],
        ['ম্যাঙ্গো জুস', 'Mango Juice', '🥭', 'Drinks', 90, 'u', 0, 6],
        ['ফিরনি', 'Firni', '🍮', 'Sweets/Dessert', 70, 'u', 0, 7],
        ['মিষ্টি দই', 'Sweet Yogurt', '🍮', 'Sweets/Dessert', 60, 'u', 0, 7],
        ['রসমালাই', 'Roshmalai', '🍥', 'Sweets/Dessert', 80, 'u', 0, 5],
        ['গুলাব জামুন', 'Gulab Jamun', '🍡', 'Sweets/Dessert', 60, 'u', 0, 6],
        ['আইসক্রিম', 'Ice Cream', '🍨', 'Sweets/Dessert', 90, 't', 120, 7],
        ['সালাদ', 'Salad', '🥗', 'Other', 40, 'u', 0, 6],
        ['পাপড়', 'Papad', '🍘', 'Other', 20, 'u', 0, 5],
    ];

    /** expense category => [name_en, emoji] */
    private const EXPENSE_CATEGORIES = [
        'ভাড়া' => ['Rent', '🏢'], 'বেতন' => ['Salary', '👥'], 'বিদ্যুৎ বিল' => ['Electricity', '💡'], 'গ্যাস বিল' => ['Gas', '🔥'],
        'ইন্টারনেট ও মোবাইল' => ['Internet', '📶'], 'মেরামত ও রক্ষণাবেক্ষণ' => ['Maintenance', '🔧'], 'বিজ্ঞাপন' => ['Marketing', '📣'],
        'প্যাকেজিং ও টিস্যু' => ['Packaging', '📦'], 'পরিষ্কার-পরিচ্ছন্নতা' => ['Cleaning', '🧹'], 'অন্যান্য' => ['Other', '💸'],
    ];

    private const EMPLOYEES = [
        ['মোঃ কামাল (হেড শেফ)', '01711000101', 'Head Chef', 28000], ['রহিম উদ্দিন (শেফ)', '01711000102', 'Chef', 18000],
        ['জসিম (কুক)', '01711000103', 'Cook', 14000], ['সুমন (ওয়েটার)', '01711000104', 'Waiter', 11000],
        ['রাব্বি (ওয়েটার)', '01711000105', 'Waiter', 11000], ['নাজমা (ক্যাশিয়ার)', '01711000106', 'Cashier', 15000],
        ['আলী (ক্লিনার)', '01711000107', 'Cleaner', 9000],
    ];

    private const SUPPLIERS = ['সততা মুরগি ভান্ডার', 'আজিজ বিফ হাউস', 'ফ্রেশ সবজি আড়ত', 'ঢাকা মসলা ঘর'];

    public function handle(): int
    {
        $existing = Shop::withoutGlobalScopes()->where('phone', self::PHONE)->first();
        $months = max(1, min(12, (int) $this->option('months')));
        $this->info('--- ডেমো রেস্টুরেন্ট: '.self::NAME.' ---');
        $this->line('Shop: '.($existing ? "আগেই আছে (ID {$existing->id})" : 'নতুন তৈরি হবে').' · ইতিহাস: '.$months.' মাস · মেনু: '.count(self::MENU).' আইটেম · টেবিল: ১২');
        if ($this->option('dry-run')) {
            $this->warn('dry-run: কিছু লেখা হয়নি।');

            return self::SUCCESS;
        }

        (new FeatureSeeder)->run();
        BusinessType::updateOrCreate(['slug' => 'restaurant'], array_merge(config('business_types.restaurant'), ['is_active' => true]));
        $password = (string) $this->option('password');

        $shop = DB::transaction(function () use ($existing, $password) {
            if ($existing) {
                $existing->features()->sync(Feature::whereIn('key', self::FEATURES)->pluck('id'));
                Tenancy::set($existing->id);

                return $existing;
            }
            $type = BusinessType::where('slug', 'restaurant')->first();

            return ShopProvisioner::provisionKeepingTenancy([
                'name' => self::NAME, 'name_en' => 'Spice Garden Restaurant', 'phone' => self::PHONE, 'area' => 'আগ্রাবাদ, চট্টগ্রাম',
                'business_type_id' => $type->id, 'sales_mode' => 'both', 'lang' => 'bn',
                'plan' => 'monthly', 'account_type' => 'demo', 'status' => 'active', 'staff_limit' => 15,
                'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addDays(365)->toDateString(),
                'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'vat_mode' => 'none', 'invoice_counter' => 1000, 'onboarded_at' => now(),
            ], 'Spice Garden Owner', self::PHONE, null, $password, self::FEATURES);
        });

        $shop = Shop::withoutGlobalScopes()->find($shop->id);
        Tenancy::set($shop->id);
        if (! $shop->catalog_slug) {
            $shop->update(['catalog_slug' => 'spice-garden-'.Str::lower(Str::random(5))]);
        }

        $products = $this->seedMenu($shop);
        $this->seedTables($shop);
        $this->seedPeople($shop);
        $cats = $this->seedExpenseCategories($shop);

        $hasHistory = DB::table('sales')->where('shop_id', $shop->id)->exists();
        if ($hasHistory && ! $this->option('rebuild-history')) {
            $this->warn('ইতিহাস আগেই আছে — নতুন করে বানাতে --rebuild-history দিন।');
        } else {
            if ($hasHistory) {
                $this->purgeHistory($shop);
            }
            $this->seedHistory($shop, $products, $cats, $months);
        }
        $this->seedLiveOrders($shop, $products);

        Tenancy::clear();
        $shop = Shop::withoutGlobalScopes()->find($shop->id);
        $this->newLine();
        $this->info('✅ সেটআপ সম্পন্ন — Shop ID '.$shop->id);
        $this->line('Owner login: '.self::PHONE.' / '.$password);
        $this->line('কাস্টমার QR মেনু: '.route('menu.show', $shop->catalog_slug).'   (টেবিল QR প্রিন্ট: More → Tables → "টেবিল QR")');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ menu, tables, people

    private function seedMenu(Shop $shop): array
    {
        $cats = ProductCategory::where('shop_id', $shop->id)->get()->keyBy('name_en');
        foreach (self::EXTRA_CATEGORIES as $en => [$bn, $emoji]) {
            $cats[$en] ??= ProductCategory::create(['shop_id' => $shop->id, 'name' => $bn, 'name_en' => $en, 'emoji' => $emoji]);
        }
        $unit = \App\Models\Unit::where('shop_id', $shop->id)->first();
        $out = [];
        foreach (self::MENU as [$bn, $en, $emoji, $cat, $price, $mode, $stock, $weight]) {
            $out[] = ['p' => Product::updateOrCreate(['shop_id' => $shop->id, 'name' => $bn], [
                'name_en' => $en, 'emoji' => $emoji, 'category_id' => $cats[$cat]->id ?? null, 'unit_id' => $unit?->id,
                'cost' => round($price * 0.44), 'price' => $price, 'show_in_catalog' => true,
                'stock_mode' => ['u' => Product::STOCK_MODE_UNTRACKED, 't' => Product::STOCK_MODE_TRACKED, 'g' => Product::STOCK_MODE_TOGGLE][$mode],
                'stock' => $stock, 'reorder_point' => $mode === 't' ? 40 : null,
            ]), 'w' => $weight];
        }

        return $out;
    }

    private function seedTables(Shop $shop): void
    {
        $bn = ['১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯', '১০', '১১', '১২'];
        foreach ($bn as $i => $n) {
            $t = RestaurantTable::firstOrCreate(['shop_id' => $shop->id, 'name' => 'টেবিল '.$n], ['status' => 'free']);
            if (! $t->qr_token) {
                $t->update(['qr_token' => Str::lower(Str::random(12))]);
            }
        }
    }

    private function seedPeople(Shop $shop): void
    {
        foreach (self::EMPLOYEES as [$name, $phone, $role, $salary]) {
            Employee::firstOrCreate(['shop_id' => $shop->id, 'phone' => $phone], [
                'name' => $name, 'designation' => $role, 'salary_type' => 'monthly', 'basic_salary' => $salary,
                'joining_date' => now()->subMonths(8)->toDateString(), 'status' => 'active',
            ]);
        }
        foreach (self::SUPPLIERS as $name) {
            Supplier::firstOrCreate(['shop_id' => $shop->id, 'name' => $name], ['payable' => 0]);
        }
    }

    private function seedExpenseCategories(Shop $shop): array
    {
        $ids = [];
        foreach (self::EXPENSE_CATEGORIES as $bn => [$en, $emoji]) {
            $ids[$en] = ExpenseCategory::firstOrCreate(['shop_id' => $shop->id, 'name' => $bn], ['name_en' => $en, 'emoji' => $emoji])->id;
        }

        return $ids;
    }

    private function purgeHistory(Shop $shop): void
    {
        $saleIds = DB::table('sales')->where('shop_id', $shop->id)->pluck('id');
        foreach ($saleIds->chunk(1000) as $chunk) {
            DB::table('sale_payments')->whereIn('sale_id', $chunk)->delete();
            DB::table('sale_items')->whereIn('sale_id', $chunk)->delete();
        }
        DB::table('table_order_items')->where('shop_id', $shop->id)->delete();
        DB::table('sales')->where('shop_id', $shop->id)->delete();
        DB::table('table_orders')->where('shop_id', $shop->id)->delete();
        DB::table('expenses')->where('shop_id', $shop->id)->delete();
        RestaurantTable::where('shop_id', $shop->id)->update(['status' => 'free']);
        $shop->forceFill(['invoice_counter' => 1000])->save();
    }

    // ------------------------------------------------------------------ six months of bills and expenses

    private function seedHistory(Shop $shop, array $menu, array $cat, int $months): void
    {
        mt_srand(20261202); // the same history on every run
        $owner = DB::table('users')->where('shop_id', $shop->id)->where('role', 'owner')->value('id');
        $first = now()->subMonths($months)->addDay()->startOfDay();
        $today = now()->startOfDay();
        $total = (int) $first->diffInDays($today);
        $weights = array_column($menu, 'w');
        $weightSum = array_sum($weights);
        $pick = function () use ($menu, $weights, $weightSum) {
            $r = mt_rand(1, $weightSum * 100) / 100;
            foreach ($menu as $i => $m) {
                if (($r -= $weights[$i]) <= 0) {
                    return $m['p'];
                }
            }

            return $menu[0]['p'];
        };

        $invoice = (int) $shop->invoice_counter;
        $cashIn = 0.0;
        $bankIn = 0.0;
        $cashOut = 0.0;
        $bankOut = 0.0;
        $now = now();

        for ($d = $first->copy(), $n = 0; $d->lte($today); $d->addDay(), $n++) {
            $isToday = $d->isSameDay($today);
            // Friday and Saturday are the busy days; business grows ~3% a month; Ramadan-like dip is not modelled
            $dow = (int) $d->dayOfWeek;
            $busy = in_array($dow, [5, 6], true) ? 1.55 : (in_array($dow, [4], true) ? 1.15 : 1.0);
            $growth = 1 + 0.03 * ($n / 30);
            $bills = (int) round((34 * $busy * $growth) * (mt_rand(80, 120) / 100));
            if ($isToday) {
                $bills = (int) round($bills * 0.55); // the day is still going
            }

            for ($b = 0; $b < $bills; $b++) {
                $invoice++;
                $lineCount = mt_rand(1, 5);
                $items = [];
                $subtotal = 0.0;
                $cost = 0.0;
                $picked = [];
                for ($l = 0; $l < $lineCount; $l++) {
                    $p = $pick();
                    if (isset($picked[$p->id])) {
                        continue;
                    }
                    $picked[$p->id] = true;
                    $qty = mt_rand(1, 100) <= 70 ? 1 : mt_rand(2, 3);
                    $items[] = ['p' => $p, 'qty' => $qty];
                    $subtotal += $p->price * $qty;
                    $cost += $p->cost * $qty;
                }
                $discount = mt_rand(1, 100) <= 8 ? round($subtotal * mt_rand(5, 10) / 100) : 0;
                $totalAmt = $subtotal - $discount;
                $r = mt_rand(1, 100);
                $mode = $r <= 72 ? 'cash' : ($r <= 92 ? 'bkash' : 'nagad');
                $hour = mt_rand(11, 22);
                $at = $d->copy()->setTime($hour, mt_rand(0, 59), mt_rand(0, 59));
                if ($isToday && $at->gt($now)) {
                    $at = $now->copy()->subMinutes(mt_rand(1, 240));
                }

                $saleId = DB::table('sales')->insertGetId([
                    'shop_id' => $shop->id, 'user_id' => $owner, 'invoice_no' => 'INV-'.$invoice, 'date' => $at->toDateString(), 'time' => $at->toTimeString(),
                    'subtotal' => $subtotal, 'discount' => $discount, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $totalAmt,
                    'profit' => $totalAmt - $cost, 'payment_mode' => $mode, 'sale_type' => 'retail', 'counted_in_reports' => 1,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                // the bill discount is spread over the lines exactly like the checkout does it only in the stored header; lines keep list price
                DB::table('sale_items')->insert(array_map(fn ($i) => [
                    'shop_id' => $shop->id, 'sale_id' => $saleId, 'product_id' => $i['p']->id, 'product_name' => $i['p']->name, 'unit_factor' => 1,
                    'qty' => $i['qty'], 'price' => $i['p']->price, 'discount' => 0, 'cost' => $i['p']->cost, 'created_at' => $at, 'updated_at' => $at,
                ], $items));
                DB::table('sale_payments')->insert(['shop_id' => $shop->id, 'sale_id' => $saleId, 'method' => $mode, 'amount' => $totalAmt, 'created_at' => $at, 'updated_at' => $at]);
                $mode === 'cash' ? $cashIn += $totalAmt : $bankIn += $totalAmt;
            }

            // expenses of the day / month
            $exp = [];
            $day = (int) $d->day;
            // rent mid-month, salaries at month end, utilities in between — the way a restaurant really pays them
            if ($day === 10) {
                $exp[] = ['Rent', 'দোকান ভাড়া', 85000, 'bank'];
            }
            if ($day === 28) {
                $exp[] = ['Salary', 'কর্মচারীদের বেতন', 113000 + mt_rand(-2000, 3000), 'cash'];
            }
            if ($day === 15) {
                $exp[] = ['Electricity', 'বিদ্যুৎ বিল', 21000 + mt_rand(-3000, 4000), 'cash'];
            }
            if ($day === 17) {
                $exp[] = ['Gas', 'গ্যাস বিল', 15000 + mt_rand(-1500, 2500), 'cash'];
                $exp[] = ['Internet', 'ইন্টারনেট ও মোবাইল', 2500, 'cash'];
            }
            if ($day === 12) {
                $exp[] = ['Marketing', 'ফেসবুক বিজ্ঞাপন', 6000 + mt_rand(0, 4000), 'bank'];
            }
            if ($day === 18 && mt_rand(1, 100) <= 60) {
                $exp[] = ['Maintenance', 'মেরামত', 2500 + mt_rand(0, 9000), 'cash'];
            }
            if ($dow !== 5) {
                $exp[] = ['Packaging', 'টিস্যু, প্যাকেট, ক্যারি ব্যাগ', 600 + mt_rand(0, 900), 'cash'];
            }
            if ($dow === 3) {
                $exp[] = ['Cleaning', 'পরিষ্কারের সামগ্রী', 700 + mt_rand(0, 600), 'cash'];
            }
            if (mt_rand(1, 100) <= 12) {
                $exp[] = ['Other', 'খুচরা খরচ', 300 + mt_rand(0, 1200), 'cash'];
            }
            foreach ($exp as [$en, $memo, $amount, $method]) {
                DB::table('expenses')->insert([
                    'shop_id' => $shop->id, 'expense_category_id' => $cat[$en], 'memo' => $memo, 'amount' => $amount, 'method' => $method,
                    'date' => $d->toDateString(), 'created_at' => $d->copy()->setTime(10, 0), 'updated_at' => $d->copy()->setTime(10, 0),
                ]);
                $method === 'cash' ? $cashOut += $amount : $bankOut += $amount;
            }
        }

        // the books close consistently with what was recorded: opening float 1,00,000 cash
        $shop->update([
            'invoice_counter' => $invoice, 'capital' => 600000,
            'cash_balance' => round(100000 + $cashIn - $cashOut, 2), 'bank_balance' => round(500000 + $bankIn - $bankOut, 2),
        ]);
        $this->line('  '.($invoice - (int) 1000).' টি বিল ও '.DB::table('expenses')->where('shop_id', $shop->id)->count().' টি খরচ লেখা হলো।');
    }

    /** one table with a customer (QR) order waiting in the kitchen and one cooking — so the demo opens with something alive */
    private function seedLiveOrders(Shop $shop, array $menu): void
    {
        if (TableOrder::where('shop_id', $shop->id)->where('status', 'open')->exists()) {
            return;
        }
        $byName = collect($menu)->keyBy(fn ($m) => $m['p']->name_en);
        $make = function (string $tableName, array $lines, ?string $note, string $source, bool $cooking) use ($shop, $byName) {
            $table = RestaurantTable::where('shop_id', $shop->id)->where('name', $tableName)->first();
            if (! $table) {
                return;
            }
            $order = TableOrder::create(['shop_id' => $shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now()->subMinutes(12), 'order_source' => 'dine_in', 'waiter_name' => $source === 'qr' ? 'QR' : 'সুমন', 'kitchen_note' => $note]);
            $table->update(['status' => 'occupied']);
            foreach ($lines as [$name, $qty]) {
                $p = $byName[$name]['p'];
                TableOrderItem::create(['shop_id' => $shop->id, 'table_order_id' => $order->id, 'product_id' => $p->id, 'product_name' => $p->name, 'source' => $source, 'qty' => $qty, 'price' => $p->price, 'cost' => $p->cost, 'kot_printed_at' => $cooking ? now()->subMinutes(10) : null, 'created_at' => now()->subMinutes($cooking ? 12 : 2)]);
            }
        };
        $make('টেবিল ৩', [['Kacchi Biryani', 2], ['Borhani', 2], ['Salad', 1]], 'ঝাল কম', 'qr', false);
        $make('টেবিল ৫', [['Chicken Grill Half', 1], ['Naan', 3], ['Cold Drink 500ml', 2]], null, 'staff', true);
    }
}
