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
use App\Support\DemoRestaurantBackOffice;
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
        'memo_whatsapp', 'memo_print', 'restaurant_tables', 'purchases', 'damages', 'low_stock_alerts', 'accounts', 'accounting_ledger', 'expenses',
        'reports', 'export', 'cashier_management', 'activity_log', 'suppliers', 'returns', 'stock_count', 'hr_payroll', 'ingredient_tracking', 'online_business',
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

    /**
     * Dishes that come in sizes and/or with add-ons — name_en => [sizes (name => FULL price of that size), add-ons (name => extra price)].
     * The dish's own price stays its everyday size, so the six months of seeded history keeps matching the menu.
     */
    private const DISH_OPTIONS = [
        'Kacchi Biryani' => [['Half' => 230, 'Full' => 380], ['Extra borhani' => 40, 'Extra salad' => 20]],
        'Chicken Biryani' => [['Half' => 130, 'Full' => 220], ['Extra egg' => 20, 'Extra salad' => 20]],
        'Morog Polao' => [['Half' => 160, 'Full' => 260], ['Extra roast' => 90]],
        'Chicken Burger' => [['Regular' => 160, 'Large' => 240], ['Extra cheese' => 20, 'Extra patty' => 60]],
        'Beef Burger' => [['Regular' => 190, 'Large' => 270], ['Extra cheese' => 20, 'Extra patty' => 80]],
        'French Fries' => [['Regular' => 110, 'Large' => 160], ['Cheese sauce' => 30]],
        'Pizza 8 inch' => [['8 inch' => 420, '10 inch' => 560, '12 inch' => 720], ['Extra cheese' => 60, 'Extra chicken' => 70]],
        'Chowmein' => [['Half' => 100, 'Full' => 170], ['Extra egg' => 20]],
        'Chicken Fried Rice' => [['Half' => 110, 'Full' => 190], ['Extra egg' => 20]],
        'Tea' => [['Regular' => 25, 'Large' => 40], ['Extra ginger' => 5]],
        'Coffee' => [['Regular' => 80, 'Large' => 120], ['Extra shot' => 30]],
        'Lassi' => [['Regular' => 90, 'Large' => 130], []],
        'Mango Juice' => [['Regular' => 90, 'Large' => 130], []],
    ];

    /** how long a dish takes, by menu category (minutes) — a few dishes override it */
    private const PREP_BY_CATEGORY = ['Biryani & Polao' => 25, 'Rice & Curry' => 15, 'Kebab/Grill' => 20, 'Fast Food' => 12, 'Chinese' => 15, 'Breakfast' => 10, 'Drinks' => 3, 'Sweets/Dessert' => 2, 'Other' => 2];

    private const PREP_OVERRIDES = ['Kacchi Biryani' => 35, 'Chicken Grill Half' => 25, 'Pizza 8 inch' => 20, 'Tandoori Roti' => 5, 'Naan' => 6, 'Plain Rice' => 4, 'Dal' => 8];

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

    /**
     * Regular customers who eat on credit and settle later (office lunches, a catering order). Each:
     * [name, phone, credit limit, bills [days ago, dishes [[name_en, qty]…], share paid at the counter 0–1, how], collections [days ago, amount, how]].
     * The books follow from these rows: every bill is a real bill (it is in the sales, the P&L and the Daily Khata), the customer's due is
     * what was left unpaid minus what was collected, and every collection carries its before / after balance.
     */
    private const CREDIT_CUSTOMERS = [
        ['ডেল্টা আইটি লিমিটেড (অফিস লাঞ্চ)', '01711000201', 40000, [
            [44, [['Chicken Biryani', 12], ['Cold Drink 500ml', 12]], 0, 'cash'], [37, [['Kacchi Biryani', 8], ['Borhani', 8]], 0, 'cash'],
            [30, [['Chicken Biryani', 14], ['Salad', 14]], 0.3, 'bkash'], [16, [['Morog Polao', 10], ['Cold Drink 500ml', 10]], 0, 'cash'],
            [9, [['Chicken Biryani', 15], ['Borhani', 15]], 0, 'cash'],
        ], [[24, 8000, 'bkash'], [6, 5000, 'cash']]],
        ['রহমান ট্রেডার্স', '01711000202', 15000, [
            [33, [['Tehari', 6], ['Dal', 6], ['Cold Drink 500ml', 6]], 0, 'cash'], [19, [['Beef Bhuna', 5], ['Naan', 10]], 0, 'cash'],
            [8, [['Chicken Rezala', 6], ['Plain Rice', 6], ['Lassi', 6]], 0.5, 'cash'],
        ], [[12, 2500, 'cash']]],
        ['আরিফ ভাই (নিয়মিত)', '01711000203', 5000, [
            [27, [['Chicken Tikka', 2], ['Naan', 4]], 0, 'cash'], [14, [['Seekh Kabab', 3], ['Tandoori Roti', 6]], 0, 'cash'], [3, [['Chicken Biryani', 2], ['Firni', 2]], 0, 'cash'],
        ], [[10, 600, 'cash']]],
        ['ফারজানা ক্যাটারিং', '01711000204', 25000, [
            [38, [['Chicken Biryani', 20], ['Borhani', 20]], 0, 'cash'], [21, [['Kacchi Biryani', 10], ['Salad', 10]], 0, 'cash'],
        ], [[30, 5200, 'bkash'], [18, 4200, 'cash']]], // settled in full — a customer with no due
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
        // ingredients + a recipe for every dish; the dish's cost becomes its recipe cost (so food costing is real)
        $ingredients = DemoRestaurantBackOffice::seedIngredients($shop);
        DemoRestaurantBackOffice::seedRecipes($shop, $products, $ingredients);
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
        $this->seedAccountingExtras($shop);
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
        $asRows = fn (array $map) => collect($map)->map(fn ($price, $name) => ['name' => (string) $name, 'price' => $price])->values()->all();
        foreach (self::MENU as [$bn, $en, $emoji, $cat, $price, $mode, $stock, $weight]) {
            [$sizes, $addons] = self::DISH_OPTIONS[$en] ?? [[], []];
            $out[] = ['p' => Product::updateOrCreate(['shop_id' => $shop->id, 'name' => $bn], [
                'name_en' => $en, 'emoji' => $emoji, 'category_id' => $cats[$cat]->id ?? null, 'unit_id' => $unit?->id,
                'cost' => round($price * 0.44), 'price' => $price, 'show_in_catalog' => true,
                'stock_mode' => ['u' => Product::STOCK_MODE_UNTRACKED, 't' => Product::STOCK_MODE_TRACKED, 'g' => Product::STOCK_MODE_TOGGLE][$mode],
                'stock' => $stock, 'reorder_point' => $mode === 't' ? 40 : null,
                'prep_minutes' => self::PREP_OVERRIDES[$en] ?? self::PREP_BY_CATEGORY[$cat] ?? null,
                'kitchen_section' => $cat === 'Drinks' ? 'bar' : 'kitchen',
                'menu_variations' => $sizes ? $asRows($sizes) : null, 'menu_addons' => $addons ? $asRows($addons) : null,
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
        DB::table('online_orders')->where('shop_id', $shop->id)->delete();
        DB::table('courier_settlements')->where('shop_id', $shop->id)->delete();
        DB::table('purchases')->where('shop_id', $shop->id)->delete();
        DB::table('suppliers')->where('shop_id', $shop->id)->update(['payable' => 0]);
        DB::table('table_order_items')->where('shop_id', $shop->id)->delete();
        DB::table('payments')->where('shop_id', $shop->id)->delete();
        DB::table('supplier_payments')->where('shop_id', $shop->id)->delete();
        DB::table('work_periods')->where('shop_id', $shop->id)->delete();
        DB::table('ingredient_wastes')->where('shop_id', $shop->id)->delete();
        DB::table('sales')->where('shop_id', $shop->id)->delete();
        DB::table('customers')->where('shop_id', $shop->id)->whereIn('phone', array_column(self::CREDIT_CUSTOMERS, 1))->delete();
        DB::table('table_orders')->where('shop_id', $shop->id)->delete();
        DB::table('expenses')->where('shop_id', $shop->id)->delete();
        DB::table('salary_payments')->where('shop_id', $shop->id)->delete();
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
        $weekCogs = [];
        // what the recipes say the sold dishes used, per week and ingredient — the purchases below follow it
        $recipeMap = DB::table('product_recipes')->where('shop_id', $shop->id)->get()->groupBy('product_id');
        $weekUse = [];
        $use = function (int $productId, float $qty, string $week) use ($recipeMap, &$weekUse) {
            foreach ($recipeMap->get($productId, collect()) as $r) {
                $weekUse[$week][$r->ingredient_id] = ($weekUse[$week][$r->ingredient_id] ?? 0) + (float) $r->qty_per_unit * $qty;
            }
        };
        $employees =DB::table('employees')->where('shop_id', $shop->id)->get(['id', 'basic_salary'])->all();
        $riders = DemoRestaurantBackOffice::seedRiders($shop);
        $channels = DemoRestaurantBackOffice::seedChannels($shop, $riders);
        $channelWeight = array_sum(array_column($channels, 'weight'));
        $chCounter = array_fill_keys(array_column($channels, 'id'), 1000);
        $onlineRows = [];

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

            $wk = $d->copy()->startOfWeek()->toDateString();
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
                $weekCogs[$wk] = ($weekCogs[$wk] ?? 0) + $cost;
                foreach ($items as $i) {
                    $use($i['p']->id, (float) $i['qty'], $wk);
                }
            }

            // ---- online orders of the day: own riders, cash-on-delivery or bKash/Nagad prepaid
            $onlineN = (int) round($bills * 0.2 * (mt_rand(70, 130) / 100));
            $age = (int) $d->diffInDays($today);
            for ($o = 0; $o < $onlineN; $o++) {
                $invoice++;
                $items = [];
                $sub = 0.0;
                $cost = 0.0;
                $picked = [];
                for ($l = 0, $lines = mt_rand(1, 4); $l < $lines; $l++) {
                    $p = $pick();
                    if (isset($picked[$p->id])) {
                        continue;
                    }
                    $picked[$p->id] = true;
                    $qty = mt_rand(1, 100) <= 65 ? 1 : mt_rand(2, 3);
                    $items[] = ['p' => $p, 'qty' => $qty];
                    $sub += $p->price * $qty;
                    $cost += $p->cost * $qty;
                }
                $r = mt_rand(1, $channelWeight);
                $ch = $channels[0];
                foreach ($channels as $c) {
                    if (($r -= $c['weight']) <= 0) {
                        $ch = $c;
                        break;
                    }
                }
                $rider = $riders[mt_rand(0, count($riders) - 1)];
                $roll = mt_rand(1, 100);
                if ($age >= 3) {
                    $status = $roll <= 90 ? 'delivered' : ($roll <= 94 ? 'cancelled' : ($roll <= 97 ? 'failed' : 'returned'));
                } elseif ($age >= 1) {
                    $status = $roll <= 82 ? 'delivered' : ($roll <= 92 ? 'in_transit' : 'handed_to_courier');
                } else {
                    $status = ['pending', 'confirmed', 'packed', 'handed_to_courier', 'in_transit', 'delivered'][mt_rand(0, 5)];
                }
                $delivery = mt_rand(1, 100) <= 70 ? 60 : 80;
                $prepaid = mt_rand(1, 100) <= 35;
                $at = $d->copy()->setTime(mt_rand(11, 21), mt_rand(0, 59), mt_rand(0, 59));
                if ($isToday && $at->gt($now)) {
                    $at = $now->copy()->subMinutes(mt_rand(5, 200));
                }
                // a cancelled, failed or returned order took no prepayment; everything else the customer prepaid is already in the bank
                $prepaid = $prepaid && ! in_array($status, ['cancelled', 'failed', 'returned'], true);
                $delivered = $status === 'delivered';
                $deliveredAt = $delivered ? $at->copy()->addMinutes(mt_rand(35, 80)) : null;
                if ($deliveredAt && $deliveredAt->gt($now)) {
                    $deliveredAt = $now->copy();
                }
                $saleId = DB::table('sales')->insertGetId([
                    'shop_id' => $shop->id, 'user_id' => $owner, 'invoice_no' => 'INV-'.$invoice, 'date' => $at->toDateString(), 'time' => $at->toTimeString(),
                    'subtotal' => $sub, 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => $delivery, 'vat' => 0, 'total' => $sub + $delivery, 'profit' => $sub - $cost,
                    'payment_mode' => 'split', 'sale_type' => 'online', 'counted_in_reports' => $delivered ? 1 : 0,
                    'voided_at' => $status === 'cancelled' ? $at : null, 'voided_reason' => $status === 'cancelled' ? 'অর্ডার বাতিল' : null,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                DB::table('sale_items')->insert(array_map(fn ($i) => [
                    'shop_id' => $shop->id, 'sale_id' => $saleId, 'product_id' => $i['p']->id, 'product_name' => $i['p']->name, 'unit_factor' => 1,
                    'qty' => $i['qty'], 'price' => $i['p']->price, 'discount' => 0, 'cost' => $i['p']->cost, 'created_at' => $at, 'updated_at' => $at,
                ], $items));
                $cod = $prepaid ? $delivery : $sub + $delivery;
                if ($prepaid) {
                    DB::table('sale_payments')->insert(['shop_id' => $shop->id, 'sale_id' => $saleId, 'method' => 'bkash', 'amount' => $sub, 'created_at' => $at, 'updated_at' => $at]);
                    $bankIn += $sub; // the order form puts a prepayment into the bank balance at once, delivered or not
                }
                DB::table('sale_payments')->insert(['shop_id' => $shop->id, 'sale_id' => $saleId, 'method' => 'cod', 'amount' => $cod, 'created_at' => $at, 'updated_at' => $at]);
                $chCounter[$ch['id']]++;
                $orderId = DB::table('online_orders')->insertGetId([
                    'shop_id' => $shop->id, 'channel_id' => $ch['id'], 'sale_id' => $saleId, 'order_number' => $ch['prefix'].'-'.$chCounter[$ch['id']], 'status' => $status,
                    'courier_id' => in_array($status, ['pending', 'confirmed', 'packed', 'cancelled'], true) ? null : $rider['id'], 'courier_charge' => $delivered ? $rider['fee'] : 0,
                    'is_outside_dhaka' => 0, 'delivery_charge' => $delivery, 'cod_amount' => $cod, 'delivered_at' => $deliveredAt,
                    'cancelled_at' => $status === 'cancelled' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
                ]);
                if ($delivered) {
                    $weekCogs[$wk] = ($weekCogs[$wk] ?? 0) + $cost;
                    foreach ($items as $i) {
                        $use($i['p']->id, (float) $i['qty'], $wk);
                    }
                    $onlineRows[] = ['id' => $orderId, 'courier' => $rider['id'], 'cod' => $cod, 'day' => $deliveredAt->toDateString()];
                }
            }

            // expenses of the day / month
            $exp = [];
            $day = (int) $d->day;
            // rent mid-month, salaries at month end, utilities in between — the way a restaurant really pays them
            if ($day === 10) {
                $exp[] = ['Rent', 'দোকান ভাড়া', 85000, 'bank'];
            }
            if ($day === 28) {
                $exp[] = ['Salary', 'কর্মচারীদের বেতন', $this->monthSalaries($employees), 'cash'];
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

        // what each rider handed in, week by week (the last 3 days stay with the riders: that is their outstanding balance)
        $cutoffLimit = $today->copy()->subDays(3)->toDateString();
        $settledIds = [];
        for ($s = $first->copy()->next(\Carbon\Carbon::SUNDAY); $s->lte($today->copy()->addDays(6)); $s->addWeek()) {
            $cut = min($s->toDateString(), $cutoffLimit);
            foreach ($riders as $rd) {
                $due = array_values(array_filter($onlineRows, fn ($x) => $x['courier'] === $rd['id'] && ! isset($settledIds[$x['id']]) && $x['day'] <= $cut));
                if (! $due) {
                    continue;
                }
                $expected = array_sum(array_column($due, 'cod'));
                $received = mt_rand(1, 100) <= 12 ? $expected - mt_rand(2, 10) * 10 : $expected;
                $when = \Carbon\Carbon::parse(min($s->toDateString(), $today->toDateString()))->setTime(20, 30);
                $sid = DB::table('courier_settlements')->insertGetId([
                    'shop_id' => $shop->id, 'courier_id' => $rd['id'], 'expected_amount' => $expected, 'received_amount' => $received, 'difference' => $received - $expected,
                    'note' => $received < $expected ? 'কিছু টাকা কম জমা — পরের বার সমন্বয়' : null, 'settled_by' => $owner, 'settled_at' => $when, 'created_at' => $when, 'updated_at' => $when,
                ]);
                $ids = array_column($due, 'id');
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::table('online_orders')->whereIn('id', $chunk)->update(['cod_settled_at' => $when, 'courier_settlement_id' => $sid]);
                }
                foreach ($ids as $id) {
                    $settledIds[$id] = true;
                }
                $cashIn += $received;
            }
        }
        foreach ($channels as $c) {
            DB::table('sales_channels')->where('id', $c['id'])->update(['order_counter' => $chCounter[$c['id']] + 1]);
        }

        // ingredient purchases that follow what was really sold: one per supplier per week, the last 3 weeks on credit
        $purchaseCash = $this->seedPurchases($shop, $weekUse, $today);
        $cashOut += $purchaseCash[0];
        $bankOut += $purchaseCash[1];

        // the books close consistently with what was recorded: opening float 1,00,000 cash
        $shop->update([
            'invoice_counter' => $invoice, 'capital' => 600000,
            'cash_balance' => round(100000 + $cashIn - $cashOut, 2), 'bank_balance' => round(500000 + $bankIn - $bankOut, 2),
        ]);
        $this->line('  '.($invoice - (int) 1000).' টি বিল ও '.DB::table('expenses')->where('shop_id', $shop->id)->count().' টি খরচ লেখা হলো।');
    }

    /**
     * What the month's salaries come to — every employee's basic pay with the odd bonus or absence deduction. It is booked ONCE, as the
     * owner's "Salary" expense: the HR payroll screen (salary_payments) would take the same money out of the drawer a second time, so this
     * demo does not write payroll rows (the owner can run payroll live on the demo, which then does).
     */
    private function monthSalaries(array $employees): float
    {
        $total = 0.0;
        foreach ($employees as $e) {
            $bonus = mt_rand(1, 100) <= 6 ? mt_rand(5, 20) * 100 : 0;
            $absent = mt_rand(1, 100) <= 12 ? mt_rand(1, 2) : 0;
            $deduct = round((float) $e->basic_salary / 30 * $absent, 2);
            $net = round((float) $e->basic_salary + $bonus - $deduct, 2);
            $total += $net;
        }

        return $total;
    }

    /**
     * One purchase batch per supplier per week sized to that week's food cost; the supplier's group decides which ingredients.
     * The last three weeks are bought on credit (they show as supplier dues), older ones paid in cash/bank.
     *
     * @return array{0: float, 1: float} cash paid out, bank paid out
     */
    private function seedPurchases(Shop $shop, array $weekUse, Carbon $today): array
    {
        $suppliers = Supplier::where('shop_id', $shop->id)->orderBy('id')->get()->all();
        $supplierOf = ['poultry' => 0, 'meat' => 1, 'veg' => 2, 'dry' => 3];
        $groupOf = [];
        foreach (DemoRestaurantBackOffice::INGREDIENTS as $name => $def) {
            $groupOf[$name] = $def[4];
        }
        $ing = \App\Models\Ingredient::where('shop_id', $shop->id)->get();
        $cash = 0.0;
        $bank = 0.0;
        $payable = [];
        ksort($weekUse);
        // every week each ingredient that the sold dishes used is bought again — a little more than the recipes say (trim, spoilage, a
        // fuller shelf), so "purchased" and "used by recipe" in the ingredient table move together
        foreach ($weekUse as $weekStart => $uses) {
            foreach ($ing as $i) {
                $used = (float) ($uses[$i->id] ?? 0);
                if ($used <= 0) {
                    continue;
                }
                $group = $groupOf[$i->name] ?? 'dry';
                $date = Carbon::parse($weekStart)->addDays(['poultry' => 1, 'meat' => 2, 'veg' => 1, 'dry' => 3][$group] ?? 1);
                if ($date->gt($today)) {
                    continue;
                }
                $qty = $used * (1 + mt_rand(2, 9) / 100);
                $qty = $i->unit === 'piece' || $i->unit === 'packet' ? (float) ceil($qty) : round($qty, 3);
                $amount = round($qty * (float) $i->cost, 2);
                if ($amount < 1) {
                    continue;
                }
                $supplier = $suppliers[$supplierOf[$group]] ?? null;
                $method = $date->gte($today->copy()->subDays(21)) ? 'credit' : (mt_rand(1, 100) <= 70 ? 'cash' : 'bank');
                DB::table('purchases')->insert([
                    'shop_id' => $shop->id, 'supplier' => $supplier?->name, 'supplier_id' => $supplier?->id, 'memo' => 'সাপ্তাহিক বাজার — '.$i->name,
                    'ingredient_id' => $i->id, 'qty' => $qty, 'amount' => $amount, 'method' => $method,
                    'status' => 'received', 'date' => $date->toDateString(), 'created_at' => $date->copy()->setTime(9, 30), 'updated_at' => $date->copy()->setTime(9, 30),
                ]);
                if ($method === 'cash') {
                    $cash += $amount;
                } elseif ($method === 'bank') {
                    $bank += $amount;
                } elseif ($supplier) {
                    $payable[$supplier->id] = ($payable[$supplier->id] ?? 0) + $amount;
                }
            }
        }
        foreach ($payable as $id => $amt) {
            Supplier::where('id', $id)->update(['payable' => round($amt, 2)]);
        }

        return [$cash, $bank];
    }

    // ------------------------------------------------------------------ what a real restaurant's books also hold

    /**
     * Suppliers paid in instalments, a few regular customers who eat on credit and settle later, and a cash-drawer shift for every recent
     * day. Additive and idempotent — each part is skipped once it exists — and it works on the books as they stand (the shop's cash and
     * bank balances move by exactly what it records), so it also tops up a demo built before it existed without touching its history.
     */
    private function seedAccountingExtras(Shop $shop): void
    {
        mt_srand(20261203);
        $this->seedSupplierPayments($shop);
        $this->seedCreditCustomers($shop);
        $this->seedIngredientWaste($shop);
        $this->seedShifts($shop);
    }

    /** two instalments per supplier we owe — one in cash, one by bKash — each with the balance the supplier was owed just before it */
    private function seedSupplierPayments(Shop $shop): void
    {
        if (DB::table('supplier_payments')->where('shop_id', $shop->id)->exists()) {
            return;
        }
        $owner = DB::table('users')->where('shop_id', $shop->id)->where('role', 'owner')->value('id');
        $today = now()->startOfDay();
        $cashOut = 0.0;
        $bankOut = 0.0;

        foreach (Supplier::where('shop_id', $shop->id)->where('payable', '>', 0)->orderBy('id')->get() as $s) {
            // what was bought on credit, by day — the balance on any day is that so far minus what was paid before it
            $credit = DB::table('purchases')->where('shop_id', $shop->id)->where('supplier_id', $s->id)->where('method', 'credit')->where('status', 'received')
                ->selectRaw('date, SUM(amount) as amount')->groupBy('date')->pluck('amount', 'date')->map(fn ($v) => (float) $v)->all();
            $paid = 0.0;
            foreach ([[10, 0.35, 'cash'], [4, 0.25, 'bkash']] as [$ago, $share, $method]) {
                $day = $today->copy()->subDays($ago);
                $before = round(array_sum(array_filter($credit, fn ($amount, $date) => $date <= $day->toDateString(), ARRAY_FILTER_USE_BOTH)) - $paid, 2);
                $amount = min($before, max(100, round($before * $share / 100) * 100));
                if ($before < 100 || $amount <= 0) {
                    continue;
                }
                DB::table('supplier_payments')->insert([
                    'shop_id' => $shop->id, 'supplier_id' => $s->id, 'user_id' => $owner, 'amount' => $amount, 'payable_before' => $before, 'payable_after' => round($before - $amount, 2),
                    'method' => $method, 'date' => $day->toDateString(), 'created_at' => $day->copy()->setTime(15, 20), 'updated_at' => $day->copy()->setTime(15, 20),
                ]);
                $paid += $amount;
                $method === 'cash' ? $cashOut += $amount : $bankOut += $amount;
            }
            if ($paid > 0) {
                DB::table('suppliers')->where('id', $s->id)->update(['payable' => DB::raw('payable - '.round($paid, 2))]);
            }
        }
        DB::table('shops')->where('id', $shop->id)->update(['cash_balance' => DB::raw('cash_balance - '.round($cashOut, 2)), 'bank_balance' => DB::raw('bank_balance - '.round($bankOut, 2))]);
    }

    /** the regular customers of CREDIT_CUSTOMERS: real credit (or part-paid) bills and the collections that settle them */
    private function seedCreditCustomers(Shop $shop): void
    {
        $dishes = Product::where('shop_id', $shop->id)->get()->keyBy('name_en');
        $owner = DB::table('users')->where('shop_id', $shop->id)->where('role', 'owner')->value('id');
        $today = now()->startOfDay();
        $invoice = (int) DB::table('shops')->where('id', $shop->id)->value('invoice_counter');
        $cashIn = 0.0;
        $bankIn = 0.0;

        foreach (self::CREDIT_CUSTOMERS as [$name, $phone, $limit, $bills, $collections]) {
            if (DB::table('customers')->where('shop_id', $shop->id)->where('phone', $phone)->exists()) {
                continue;
            }
            $customerId = DB::table('customers')->insertGetId([
                'shop_id' => $shop->id, 'name' => $name, 'phone' => $phone, 'credit_limit' => $limit, 'due' => 0, 'total_spent' => 0, 'visits' => 0,
                'created_at' => $today->copy()->subDays(60), 'updated_at' => $today->copy()->subDays(60),
            ]);

            // bills and collections in the order they happened, oldest first
            $events = [];
            foreach ($bills as $b) {
                $events[] = ['ago' => $b[0], 'kind' => 'bill', 'lines' => $b[1], 'share' => $b[2], 'how' => $b[3]];
            }
            foreach ($collections as $c) {
                $events[] = ['ago' => $c[0], 'kind' => 'collect', 'amount' => $c[1], 'how' => $c[2]];
            }
            usort($events, fn ($x, $y) => $y['ago'] <=> $x['ago']);

            $due = 0.0;
            $spent = 0.0;
            $visits = 0;
            foreach ($events as $ev) {
                $day = $today->copy()->subDays($ev['ago']);
                if ($ev['kind'] === 'bill') {
                    $at = $day->copy()->setTime(13, mt_rand(0, 40), mt_rand(0, 59));
                    $items = [];
                    $total = 0.0;
                    $cost = 0.0;
                    foreach ($ev['lines'] as [$dish, $qty]) {
                        $p = $dishes[$dish];
                        $items[] = ['p' => $p, 'qty' => $qty];
                        $total += (float) $p->price * $qty;
                        $cost += (float) $p->cost * $qty;
                    }
                    $paidNow = round($total * $ev['share']);
                    $invoice++; // the shop's counter holds the LAST number used
                    $saleId = DB::table('sales')->insertGetId([
                        'shop_id' => $shop->id, 'user_id' => $owner, 'customer_id' => $customerId, 'invoice_no' => 'INV-'.$invoice, 'date' => $at->toDateString(), 'time' => $at->toTimeString(),
                        'subtotal' => $total, 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $total, 'profit' => $total - $cost,
                        'payment_mode' => $paidNow > 0 ? 'split' : 'credit', 'sale_type' => 'retail', 'counted_in_reports' => 1, 'created_at' => $at, 'updated_at' => $at,
                    ]);
                    DB::table('sale_items')->insert(array_map(fn ($i) => [
                        'shop_id' => $shop->id, 'sale_id' => $saleId, 'product_id' => $i['p']->id, 'product_name' => $i['p']->name, 'unit_factor' => 1,
                        'qty' => $i['qty'], 'price' => $i['p']->price, 'discount' => 0, 'cost' => $i['p']->cost, 'created_at' => $at, 'updated_at' => $at,
                    ], $items));
                    if ($paidNow > 0) {
                        DB::table('sale_payments')->insert(['shop_id' => $shop->id, 'sale_id' => $saleId, 'method' => $ev['how'], 'amount' => $paidNow, 'created_at' => $at, 'updated_at' => $at]);
                        $ev['how'] === 'cash' ? $cashIn += $paidNow : $bankIn += $paidNow;
                    }
                    $due += $total - $paidNow;
                    $spent += $total;
                    $visits++;
                } else {
                    $amount = min((float) $ev['amount'], $due);
                    if ($amount <= 0) {
                        continue;
                    }
                    $at = $day->copy()->setTime(17, mt_rand(0, 50));
                    DB::table('payments')->insert([
                        'shop_id' => $shop->id, 'customer_id' => $customerId, 'user_id' => $owner, 'amount' => $amount, 'due_before' => round($due, 2), 'due_after' => round($due - $amount, 2),
                        'method' => $ev['how'], 'date' => $day->toDateString(), 'created_at' => $at, 'updated_at' => $at,
                    ]);
                    $due -= $amount;
                    $ev['how'] === 'cash' ? $cashIn += $amount : $bankIn += $amount;
                }
            }
            DB::table('customers')->where('id', $customerId)->update(['due' => round($due, 2), 'total_spent' => round($spent, 2), 'visits' => $visits]);
        }

        DB::table('shops')->where('id', $shop->id)->update([
            'invoice_counter' => $invoice, 'cash_balance' => DB::raw('cash_balance + '.round($cashIn, 2)), 'bank_balance' => DB::raw('bank_balance + '.round($bankIn, 2)),
        ]);
    }

    /**
     * What every kitchen throws away: a write-off every few days — spoiled chicken, expired milk and curd, soft tomatoes, a spilled
     * bottle of oil. Each row carries the ingredient's cost per unit and the loss it caused, exactly as the Ingredients screen writes
     * it, so the wastage table, the Profit & Loss line and the ingredient stock table all show real figures. History is written
     * straight to the table (like the bills) — the ingredient shelf figures are the demo's own and are not touched.
     */
    private function seedIngredientWaste(Shop $shop): void
    {
        if (DB::table('ingredient_wastes')->where('shop_id', $shop->id)->exists()) {
            return;
        }
        $owner = DB::table('users')->where('shop_id', $shop->id)->where('role', 'owner')->value('id');
        $today = now()->startOfDay();
        $byName = DB::table('ingredients')->where('shop_id', $shop->id)->get()->keyBy('name');
        // [ingredient, smallest, largest quantity, reasons it is thrown away for, a note]
        $kinds = [
            ['মুরগি', 0.5, 1.5, ['spoiled', 'expired'], 'ফ্রিজে রাখা মুরগি নষ্ট'], ['টমেটো', 0.5, 2, ['spoiled'], 'নরম হয়ে গেছে'], ['শসা/সালাদ', 0.5, 1.5, ['spoiled'], 'সালাদের শসা নষ্ট'],
            ['দুধ', 1, 3, ['expired'], 'মেয়াদ শেষ'], ['টক দই', 0.5, 2, ['expired'], 'মেয়াদ শেষ'], ['ইলিশ মাছ', 0.3, 0.8, ['spoiled'], 'ফ্রিজ বন্ধ ছিল'],
            ['ডিম', 3, 12, ['other'], 'ভাঙা ডিম'], ['পেঁয়াজ', 1, 3, ['spoiled'], 'পচে গেছে'], ['সয়াবিন তেল', 0.5, 2, ['spilled'], 'তেল পড়ে গেছে'],
        ];
        $rows = [];
        for ($ago = 59; $ago >= 0; $ago--) {
            if (mt_rand(1, 100) > 30) {
                continue;
            }
            [$name, $min, $max, $reasons, $note] = $kinds[mt_rand(0, count($kinds) - 1)];
            $i = $byName[$name] ?? null;
            if (! $i) {
                continue;
            }
            $piece = in_array($i->unit, ['piece', 'packet'], true);
            $qty = $piece ? (float) mt_rand((int) $min, (int) $max) : round($min + (mt_rand(0, 100) / 100) * ($max - $min), 1);
            $day = $today->copy()->subDays($ago);
            $at = $day->copy()->setTime(mt_rand(15, 22), mt_rand(0, 59));
            $rows[] = [
                'shop_id' => $shop->id, 'ingredient_id' => $i->id, 'user_id' => $owner, 'ingredient_name' => $i->name, 'unit' => $i->unit, 'reason' => $reasons[mt_rand(0, count($reasons) - 1)],
                'qty' => $qty, 'unit_cost' => $i->cost, 'loss' => round($qty * (float) $i->cost, 2), 'note' => $note, 'date' => $day->toDateString(), 'created_at' => $at, 'updated_at' => $at,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ingredient_wastes')->insert($chunk);
        }
    }

    /**
     * One cash-drawer shift for each of the last 21 days (today's is still open), built from the books as they stand: the app's cash
     * record moved by that day's cash flows, so the drawer should hold the opening float plus that; most days the cashier counts exactly
     * that, a few are a little short or over. A heavy payout day (salary) starts with a bigger float, as the owner tops the drawer up.
     */
    private function seedShifts(Shop $shop): void
    {
        if (DB::table('work_periods')->where('shop_id', $shop->id)->exists()) {
            return;
        }
        $owner = DB::table('users')->where('shop_id', $shop->id)->where('role', 'owner')->value('id');
        $today = now()->startOfDay();
        $days = 21;
        $moved = self::cashMovementByDay($shop->id, $today->copy()->subDays($days - 1)->toDateString(), $today->toDateString());
        // the ledger balance at the start of the first day: what it is now, less everything that moved since
        $running = (float) DB::table('shops')->where('id', $shop->id)->value('cash_balance') - array_sum($moved);

        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $change = round($moved[$day->toDateString()] ?? 0.0, 2);
            $opening = 20000 + max(0, ceil(-$change / 1000) * 1000);
            $openedAt = $day->copy()->setTime(10, 30)->min(now()->subMinutes(5)); // today's shift cannot have opened in the future
            $row = [
                'shop_id' => $shop->id, 'opened_by' => $owner, 'opened_at' => $openedAt, 'opening_cash' => $opening, 'cash_balance_at_open' => round($running, 2),
                'created_at' => $openedAt, 'updated_at' => $openedAt,
            ];
            if ($i > 0) {
                $roll = mt_rand(1, 100);
                $variance = $roll <= 80 ? 0 : ($roll <= 93 ? -mt_rand(1, 15) * 10 : mt_rand(1, 6) * 10);
                $row += [
                    'closed_at' => $day->copy()->setTime(23, 15), 'closing_cash' => $opening + $change + $variance, 'cash_balance_at_close' => round($running + $change, 2),
                    'variance' => $variance, 'updated_at' => $day->copy()->setTime(23, 15),
                ];
            }
            DB::table('work_periods')->insert($row);
            $running += $change;
        }
    }

    /**
     * How much the shop's CASH moved on each day between two dates (a date => signed amount map): cash taken at the counter, cash
     * collected from customers and from couriers, less cash expenses, cash purchases and cash paid to suppliers. This is the rule the
     * demo's own books are written by, so over the shop's whole life it adds up to its cash balance (a test proves it).
     *
     * @return array<string,float>
     */
    public static function cashMovementByDay(int $shopId, string $from, string $to): array
    {
        $between = fn ($q, string $col) => $q->whereDate($col, '>=', $from)->whereDate($col, '<=', $to);
        $sum = fn ($q, string $dateExpr, string $amountExpr) => $q->selectRaw("{$dateExpr} as d, SUM({$amountExpr}) as a")->groupBy(DB::raw($dateExpr))->pluck('a', 'd');

        $in = [
            $sum($between(DB::table('sale_payments as sp')->join('sales as s', 's.id', '=', 'sp.sale_id')->where('sp.shop_id', $shopId)->where('sp.method', 'cash')->whereNull('s.voided_at')->where('s.counted_in_reports', 1), 's.date'), 's.date', 'sp.amount'),
            $sum($between(DB::table('payments')->where('shop_id', $shopId)->where('method', 'cash'), 'date'), 'date', 'amount'),
            $sum($between(DB::table('courier_settlements')->where('shop_id', $shopId), 'settled_at'), 'DATE(settled_at)', 'received_amount'),
        ];
        $out = [
            $sum($between(DB::table('expenses')->where('shop_id', $shopId)->where('method', 'cash'), 'date'), 'date', 'amount'),
            $sum($between(DB::table('purchases')->where('shop_id', $shopId)->where('method', 'cash')->where('status', 'received'), 'date'), 'date', 'amount'),
            $sum($between(DB::table('supplier_payments')->where('shop_id', $shopId)->where('method', 'cash'), 'date'), 'date', 'amount'),
        ];

        $net = [];
        foreach ($in as $map) {
            foreach ($map as $d => $a) {
                $net[substr((string) $d, 0, 10)] = ($net[substr((string) $d, 0, 10)] ?? 0.0) + (float) $a;
            }
        }
        foreach ($out as $map) {
            foreach ($map as $d => $a) {
                $net[substr((string) $d, 0, 10)] = ($net[substr((string) $d, 0, 10)] ?? 0.0) - (float) $a;
            }
        }

        return $net;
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
            foreach ($lines as $line) {
                [$name, $qty] = $line;
                $extra = $line[2] ?? []; // a size/add-ons label with its price, and/or a note for the kitchen
                $p = $byName[$name]['p'];
                TableOrderItem::create(['shop_id' => $shop->id, 'table_order_id' => $order->id, 'product_id' => $p->id, 'product_name' => $p->name, 'source' => $source, 'options' => $extra['options'] ?? null, 'note' => $extra['note'] ?? null, 'qty' => $qty, 'price' => $extra['price'] ?? $p->price, 'cost' => $p->cost, 'kot_printed_at' => $cooking ? now()->subMinutes(10) : null, 'created_at' => now()->subMinutes($cooking ? 12 : 2)]);
            }
        };
        $make('টেবিল ৩', [['Kacchi Biryani', 2, ['options' => 'Full + Extra borhani', 'price' => 420, 'note' => 'একটায় ঝাল একদম কম']], ['Borhani', 2], ['Salad', 1]], 'ঝাল কম', 'qr', false);
        $make('টেবিল ৫', [['Chicken Grill Half', 1], ['Naan', 3, ['note' => 'গরম গরম']], ['Cold Drink 500ml', 2]], null, 'staff', true);
    }
}
