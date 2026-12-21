<?php

namespace App\Console\Commands;

use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Support\ShopProvisioner;
use App\Support\Tenancy;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * DOLCE — a DEMO account for the Chattogram fashion house DOLCE (Concord Khulshi Town Centre), shown to them as a prospective client (2026-12-21).
 *
 *   DOLCE — Head Office          (the owner's login; sees every branch, reports and the transfer screen; no sales floor)
 *     ├─ DOLCE — Central Warehouse (is_warehouse: every purchase lands here, nothing is sold from it)
 *     ├─ DOLCE · Ladies & Kids     (outlet: shops 256 and 271, first floor)
 *     └─ DOLCE men                 (outlet: shop 222, first floor)
 *
 * Every outlet keeps its OWN stock; goods travel warehouse -> outlet through the stock-transfer screen, and because the head office has `transfer_confirmation` an outlet must
 * accept a delivery before it can sell it. The catalogue (about 40 articles in ladies / kids / men, each with colours and sizes) is SAMPLE data modelled on what the two shops
 * publicly sell; the owner replaces it with his own. Prices and costs are made up.
 *
 * Nothing here touches any other shop: everything is keyed by the demo owner's phone, the only switch that changes how the app looks is `dolce_theme`, and a re-run
 * only re-syncs features/logo/staff and tops the catalogue up. The sales history is a separate command (`shop:demo-dolce`), run after this one.
 *
 *   php artisan shop:setup-dolce-demo [--password=] [--dry-run] [--rollback]
 */
class SetupDolceDemo extends Command
{
    protected $signature = 'shop:setup-dolce-demo {--password= : the one password every DOLCE demo login shares} {--dry-run} {--rollback}';

    protected $description = 'DOLCE demo account: head office + central warehouse + 2 outlets (Ladies & Kids, men), logo, staff and a sample catalogue. Re-runnable. --rollback removes it (refuses once a sale exists).';

    public const OWNER_PHONE = '01800000701';

    public const WAREHOUSE_PHONE = '01800000702';

    public const LADIES_MANAGER = '01800000711';

    public const MEN_MANAGER = '01800000712';

    public const LADIES_CASHIER = '01800000721';

    public const MEN_CASHIER = '01800000722';

    private const FEATURE_KEYS = [
        'memo_whatsapp', 'memo_print', 'barcode_printing', 'purchases', 'purchase_orders', 'damages', 'returns', 'stock_count', 'low_stock_alerts', 'suppliers',
        'product_variants', 'sub_categories', 'promotions', 'loyalty_points', 'season_campaigns', 'dead_stock_clearance', 'daily_owner_summary', 'credit_limit',
        'accounts', 'expenses', 'reports', 'export', 'cashier_management', 'activity_log', 'hr_payroll', 'whatsapp_bulk', 'shop_backup', 'wholesale_pricing',
        'transfer_confirmation', 'dolce_theme', 'discount_limit', 'payment_accounts',
        'mobile_drawer', // phone: a menu button in the header slides every option in from the side
        'no_due_sales', // DOLCE does not sell on credit: no বাকি button, tab or due totals anywhere
    ];

    /** the phone's bottom bar: Stock and Reports (instead of the default Stock and Due) */
    public const MOBILE_NAV = ['stock', 'reports'];

    /** the most a login may discount on one bill, in percent (feature discount_limit) — the owner is never limited */
    public const CASHIER_DISCOUNT_MAX = 10;

    public const MANAGER_DISCOUNT_MAX = 15;

    /** a delivery is confirmed at the HEAD OFFICE's switch, same convention as shared_catalog (the root shop's grant is what the mechanism reads) */
    private const MAIN_ONLY_FEATURES = ['transfer_confirmation'];

    public const SHOP_FOOTER = 'ধন্যবাদ — আবার আসবেন!';

    public const EXCHANGE_POLICY = 'পণ্য পরিবর্তন: ক্রয়ের ৭ দিনের মধ্যে ট্যাগ ও মেমোসহ অব্যবহৃত পণ্য বদলানো যাবে।';

    /** The two outlets, as the shops publish themselves (name, floor, address and phone are public). 'dept' decides which articles are sent to the outlet. */
    public const OUTLETS = [
        'ladies' => [
            'name' => 'DOLCE · Ladies & Kids', 'name_en' => 'DOLCE', 'dept' => 'women',
            'area' => 'শপ ২৫৬ ও ২৭১ (১ম তলা), কনকর্ড খুলশী টাউন সেন্টার, জাকির হোসেন রোড, চট্টগ্রাম',
            'phone' => '01738328131', 'logo' => 'dolce.png',
            'manager' => ['Ladies outlet manager', self::LADIES_MANAGER], 'cashier' => ['Ladies counter', self::LADIES_CASHIER],
            'accounts' => [['cash', 'ক্যাশ ড্রয়ার', null], ['bkash', 'বিকাশ পার্সোনাল', '01738-328131'], ['bkash', 'বিকাশ মার্চেন্ট', '01738-328132'], ['nagad', 'নগদ', '01738-328131'], ['bank', 'সিটি ব্যাংক (চলতি)', 'A/C 1101-XXXX-001']],
        ],
        'men' => [
            'name' => 'DOLCE men', 'name_en' => 'DOLCE men', 'dept' => 'men',
            'area' => 'শপ ২২২ (১ম তলা), কনকর্ড খুলশী টাউন সেন্টার, জাকির হোসেন রোড, চট্টগ্রাম',
            'phone' => '01601633988', 'logo' => 'dolce-men.png',
            'manager' => ['Men outlet manager', self::MEN_MANAGER], 'cashier' => ['Men counter', self::MEN_CASHIER],
            'accounts' => [['cash', 'ক্যাশ ড্রয়ার', null], ['bkash', 'বিকাশ', '01601-633988'], ['nagad', 'নগদ', '01601-633988'], ['bank', 'সিটি ব্যাংক (চলতি)', 'A/C 1101-XXXX-002']],
        ],
    ];

    public const WAREHOUSE_NAME = 'DOLCE — Central Warehouse';

    public const MANAGER_PERMS = ['pos', 'sales_history', 'promotions', 'stock', 'damages', 'returns', 'stock_count', 'barcode_labels', 'customers', 'due', 'expenses', 'reports'];

    public const CASHIER_PERMS = ['pos', 'sales_history', 'customers', 'due'];

    public const WAREHOUSE_PERMS = ['stock', 'purchases', 'damages', 'stock_count', 'barcode_labels'];

    public const SUPPLIERS = [
        ['Rupayan Export Surplus', '01711000101'],
        ['Dhaka Fashion Wholesale', '01711000102'],
        ['Chattogram Knit & Wovens', '01711000103'],
        ['Banglar Denim Ltd', '01711000104'],
        ['Winter Wear Traders', '01711000105'],
    ];

    /** colour -> barcode code (a three-letter, readable style) */
    public const COLOUR_CODES = [
        'Black' => 'BLK', 'White' => 'WHT', 'Navy' => 'NVY', 'Beige' => 'BEG', 'Olive' => 'OLV', 'Maroon' => 'MRN', 'Pink' => 'PNK', 'Sky Blue' => 'SKY',
        'Red' => 'RED', 'Grey' => 'GRY', 'Camel' => 'CML', 'Mint' => 'MNT', 'Lavender' => 'LAV', 'Indigo' => 'IND', 'Khaki' => 'KHK', 'Charcoal' => 'CHR',
        'Cream' => 'CRM', 'Blue' => 'BLU', 'Mustard' => 'MUS', 'Green' => 'GRN',
    ];

    private const S4 = ['S', 'M', 'L', 'XL'];

    private const S5 = ['S', 'M', 'L', 'XL', 'XXL'];

    private const KIDS = ['2-3Y', '4-5Y', '6-7Y', '8-9Y', '10-11Y'];

    private const WPANT = ['26', '28', '30', '32', '34'];

    private const MPANT = ['30', '32', '34', '36', '38', '40'];

    private const COLLAR = ['38', '39', '40', '41', '42'];

    /**
     * [dept, category, category emoji, article code, name, brand, emoji, cost, price, sizes, colours, popularity 1-10, supplier index]
     * Brand names on the men's side are the labels the shop itself advertises; every price and cost is invented.
     */
    public static function catalog(): array
    {
        return [
            // ---------------- ladies ----------------
            ['women', 'Long Frock', '👗', 'DL-1001', 'Floral Long Frock', null, '👗', 1450, 2450, self::S4, ['Maroon', 'Navy', 'Beige'], 9, 1],
            ['women', 'Long Frock', '👗', 'DL-1002', 'Chiffon Maxi Dress', null, '👗', 1650, 2750, self::S4, ['Pink', 'Mint', 'Black'], 8, 1],
            ['women', 'Long Frock', '👗', 'DL-1003', 'Satin Evening Dress', null, '👗', 2200, 3650, self::S4, ['Black', 'Maroon'], 5, 1],
            ['women', 'Long Frock', '👗', 'DL-1004', 'Cotton Day Dress', null, '👗', 950, 1650, self::S4, ['White', 'Sky Blue', 'Lavender'], 7, 2],
            ['women', 'Pants & Denim', '👖', 'DL-1101', 'Formal Straight Pants', null, '👖', 1150, 1950, self::WPANT, ['Black', 'Navy', 'Beige'], 8, 2],
            ['women', 'Pants & Denim', '👖', 'DL-1102', 'Wide-leg Trousers', null, '👖', 1250, 2150, self::WPANT, ['Black', 'Camel', 'Olive'], 9, 2],
            ['women', 'Pants & Denim', '👖', 'DL-1103', 'Baggy Denim', null, '👖', 1350, 2350, self::WPANT, ['Indigo', 'Black', 'Sky Blue'], 9, 4],
            ['women', 'Pants & Denim', '👖', 'DL-1104', 'Stretch Leggings', null, '👖', 380, 690, ['M', 'L', 'XL'], ['Black', 'Charcoal', 'Navy', 'Maroon'], 10, 3],
            ['women', 'Winter Wear', '🧥', 'DL-1201', 'Long Wool Coat', null, '🧥', 3900, 6900, self::S4, ['Camel', 'Black', 'Charcoal'], 6, 5],
            ['women', 'Winter Wear', '🧥', 'DL-1202', 'Puffer Jacket', null, '🧥', 4300, 7600, self::S4, ['Black', 'Olive', 'Cream'], 7, 5],
            ['women', 'Winter Wear', '🧶', 'DL-1203', 'Knit Sweater', null, '🧶', 1250, 2250, self::S4, ['Cream', 'Maroon', 'Grey'], 8, 5],
            ['women', 'Winter Wear', '🧥', 'DL-1204', 'Fleece Sweatshirt', null, '🧥', 1050, 1850, self::S4, ['Grey', 'Pink', 'Navy'], 8, 5],
            ['women', 'Winter Wear', '🧣', 'DL-1205', 'Thermal Innerwear Set', null, '🧣', 790, 1450, self::S4, ['Black', 'White'], 9, 5],
            ['women', 'Ladies Tops', '👚', 'DL-1301', 'Printed Kurti', null, '👚', 780, 1390, self::S4, ['Mustard', 'Green', 'Maroon'], 8, 2],
            ['women', 'Ladies Tops', '👚', 'DL-1302', 'Ribbed Crop Tee', null, '👚', 420, 790, self::S4, ['White', 'Black', 'Pink'], 7, 3],
            // ---------------- kids ----------------
            ['women', 'Kids Wear', '🧒', 'DK-2001', 'Kids Export Frock', null, '👧', 780, 1390, self::KIDS, ['Pink', 'Sky Blue', 'Lavender'], 9, 1],
            ['women', 'Kids Wear', '🧒', 'DK-2002', 'Kids Cotton Tee Set', null, '👕', 520, 950, self::KIDS, ['Red', 'Blue', 'Mint'], 8, 3],
            ['women', 'Kids Wear', '🧒', 'DK-2003', 'Kids Denim Jeans', null, '👖', 690, 1250, self::KIDS, ['Indigo', 'Black'], 7, 4],
            ['women', 'Kids Wear', '🧒', 'DK-2004', 'Kids Padded Jacket', null, '🧥', 1650, 2950, self::KIDS, ['Navy', 'Red', 'Olive'], 6, 5],
            ['women', 'Kids Wear', '🧒', 'DK-2005', 'Kids Fleece Hoodie', null, '🧥', 850, 1550, self::KIDS, ['Grey', 'Pink', 'Navy'], 7, 5],
            // ---------------- men ----------------
            ['men', 'Shirts', '👔', 'DM-3001', 'Formal Shirt — Slim Fit', null, '👔', 1250, 2250, self::COLLAR, ['White', 'Sky Blue', 'Navy'], 9, 2],
            ['men', 'Shirts', '👔', 'DM-3002', 'Casual Check Shirt', null, '👔', 1050, 1950, self::COLLAR, ['Blue', 'Green', 'Maroon'], 8, 2],
            ['men', 'Shirts', '👔', 'DM-3003', 'Oxford Casual Shirt', null, '👔', 1150, 2050, self::COLLAR, ['White', 'Sky Blue', 'Beige'], 7, 2],
            ['men', 'Shirts', '👔', 'DM-3004', 'Linen Blend Shirt', null, '👔', 1350, 2450, self::COLLAR, ['Beige', 'Olive', 'White'], 6, 3],
            ['men', 'Pants & Denim', '👖', 'DM-3101', 'Denim — Regular Fit', null, '👖', 1450, 2650, self::MPANT, ['Indigo', 'Blue'], 9, 4],
            ['men', 'Pants & Denim', '👖', 'DM-3102', 'Black Denim — Slim Fit', null, '👖', 1550, 2850, self::MPANT, ['Black', 'Charcoal'], 9, 4],
            ['men', 'Pants & Denim', '👖', 'DM-3103', '8-pocket Cargo Pants', null, '👖', 1350, 2450, self::MPANT, ['Olive', 'Khaki', 'Black'], 8, 4],
            ['men', 'Pants & Denim', '👖', 'DM-3104', 'Chino Pants', null, '👖', 1150, 2050, self::MPANT, ['Beige', 'Navy', 'Olive'], 7, 3],
            ['men', 'T-shirts & Polo', '👕', 'DM-3201', 'Basic Crew Tee', null, '👕', 480, 950, self::S5, ['White', 'Black', 'Grey', 'Navy'], 10, 3],
            ['men', 'T-shirts & Polo', '👕', 'DM-3202', 'Classic Polo Shirt', 'U.S. Polo Assn.', '👕', 1650, 2850, self::S5, ['Navy', 'White', 'Maroon'], 8, 1],
            ['men', 'T-shirts & Polo', '👕', 'DM-3203', 'Logo Polo Shirt', 'Tommy Hilfiger', '👕', 1950, 3250, self::S5, ['Navy', 'Red', 'White'], 7, 1],
            ['men', 'T-shirts & Polo', '👕', 'DM-3204', 'Premium Polo Shirt', 'HUGO', '👕', 2350, 3950, self::S5, ['Black', 'White', 'Green'], 6, 1],
            ['men', 'T-shirts & Polo', '👕', 'DM-3205', 'Logo T-shirt', 'Calvin Klein', '👕', 1450, 2450, self::S5, ['Black', 'White', 'Grey'], 7, 1],
            ['men', 'Sweatshirts & Jackets', '🧥', 'DM-3301', 'Crew Sweatshirt', 'Jack & Jones', '🧥', 2050, 3450, self::S5, ['Grey', 'Navy', 'Black'], 7, 1],
            ['men', 'Sweatshirts & Jackets', '🧥', 'DM-3302', 'Zip Hoodie', null, '🧥', 1550, 2750, self::S5, ['Charcoal', 'Navy', 'Maroon'], 7, 5],
            ['men', 'Sweatshirts & Jackets', '🧥', 'DM-3303', 'Winter Puffer Jacket', null, '🧥', 3900, 6500, self::S5, ['Black', 'Navy', 'Olive'], 6, 5],
            ['men', 'Sweatshirts & Jackets', '🧥', 'DM-3304', 'Leather Look Jacket', null, '🧥', 3400, 5900, self::S5, ['Black', 'Camel'], 4, 5],
            ['men', 'Caps & Accessories', '🧢', 'DM-3401', 'Baseball Cap', null, '🧢', 280, 650, ['Free'], ['Black', 'Navy', 'Beige', 'White'], 9, 3],
            ['men', 'Caps & Accessories', '🧣', 'DM-3402', 'Winter Beanie', null, '🧣', 240, 590, ['Free'], ['Black', 'Grey', 'Maroon'], 8, 5],
        ];
    }

    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback();
        }

        $existing = Shop::withoutGlobalScopes()->where('phone', self::OWNER_PHONE)->first();
        $this->info('--- DOLCE ডেমো অ্যাকাউন্ট ---');
        $this->line('হেড অফিস: '.($existing ? "আগেই আছে (#{$existing->id})" : 'নতুন তৈরি হবে'));
        $this->line('সেন্ট্রাল ওয়্যারহাউস + ২টা আউটলেট (Ladies & Kids, men)');
        $this->line(count(self::catalog()).'টা স্যাম্পল আর্টিকেল, '.count(self::SUPPLIERS).'টা সাপ্লায়ার');

        if ($this->option('dry-run')) {
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি।');

            return self::SUCCESS;
        }

        $password = (string) ($this->option('password') ?: Str::password(12));
        $generated = ! $this->option('password');

        $main = DB::transaction(function () use ($existing, $password) {
            (new FeatureSeeder)->run();
            BusinessType::updateOrCreate(['slug' => 'clothing'], array_merge(config('business_types.clothing'), ['is_active' => true]));

            $common = [
                'business_type_id' => BusinessType::where('slug', 'clothing')->value('id'),
                'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'yearly', 'account_type' => 'demo', 'status' => 'active',
                'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addYear()->toDateString(),
                'vat_mode' => 'none', 'invoice_counter' => 1000, 'hardware_scanner_enabled' => true, 'return_window_days' => 7,
                'receipt_footer' => self::SHOP_FOOTER,
                'memo_settings' => ['show_exchange_policy' => true, 'exchange_policy_text' => self::EXCHANGE_POLICY],
                'default_variant_sizes' => 'S,M,L,XL,XXL', 'default_variant_colors' => 'Black, White, Navy, Beige, Maroon',
                'onboarded_at' => now(),
            ];

            if ($existing) {
                $main = $existing;
                $main->features()->sync(Feature::whereIn('key', self::FEATURE_KEYS)->pluck('id'));
            } else {
                $main = ShopProvisioner::provision(
                    $common + [
                        'name' => 'DOLCE — Head Office', 'name_en' => 'DOLCE', 'phone' => self::OWNER_PHONE, 'owner_name' => 'DOLCE Owner',
                        'area' => 'কনকর্ড খুলশী টাউন সেন্টার, জাকির হোসেন রোড, চট্টগ্রাম', 'is_head_office' => true,
                        'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'staff_limit' => 20,
                    ],
                    'DOLCE Owner', self::OWNER_PHONE, null, $password, self::FEATURE_KEYS
                );
            }
            if (! $existing) {
                // the head office never sells or stocks goods: the starter clothing categories the provisioner adds would only clutter its screens
                ProductCategory::withoutGlobalScopes()->where('shop_id', $main->id)->delete();
            }
            $main->update(['is_head_office' => true, 'mobile_nav_items' => self::MOBILE_NAV]);
            $this->applyLogo($main, 'dolce.png');

            $branchFeatureIds = Feature::whereIn('key', array_values(array_diff(self::FEATURE_KEYS, self::MAIN_ONLY_FEATURES)))->pluck('id');

            $warehouse = $this->ensureBranch($main, $common, [
                'name' => self::WAREHOUSE_NAME, 'name_en' => 'DOLCE Warehouse', 'phone' => 'PENDING-DOLCE-WH', 'is_warehouse' => true,
                'area' => 'সেন্ট্রাল ওয়্যারহাউস, চট্টগ্রাম',
            ], $branchFeatureIds, 'dolce.png');
            $this->staff($warehouse, 'Warehouse in-charge', self::WAREHOUSE_PHONE, $password, self::WAREHOUSE_PERMS);

            foreach (self::OUTLETS as $o) {
                $branch = $this->ensureBranch($main, $common, [
                    'name' => $o['name'], 'name_en' => $o['name_en'], 'phone' => $o['phone'], 'area' => $o['area'], 'is_warehouse' => false,
                ], $branchFeatureIds, $o['logo']);
                $this->staff($branch, $o['manager'][0], $o['manager'][1], $password, self::MANAGER_PERMS, self::MANAGER_DISCOUNT_MAX);
                $this->staff($branch, $o['cashier'][0], $o['cashier'][1], $password, self::CASHIER_PERMS, self::CASHIER_DISCOUNT_MAX);
                $this->ensureLists($branch);
                $this->ensureAccounts($branch, $o['accounts']);
            }

            $this->ensureLists($warehouse);
            $this->ensureAccounts($warehouse, [['cash', 'ক্যাশ ড্রয়ার', null], ['bank', 'সিটি ব্যাংক (চলতি)', 'A/C 1101-XXXX-003']]);
            foreach (self::SUPPLIERS as [$name, $phone]) {
                Supplier::withoutGlobalScopes()->firstOrCreate(['shop_id' => $warehouse->id, 'name' => $name], ['phone' => $phone]);
            }
            $this->seedCatalog($warehouse);

            return $main;
        });

        Tenancy::clear();
        $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->get(['id', 'name']);
        $this->newLine();
        $this->info("✅ DOLCE ডেমো তৈরি — হেড অফিস #{$main->id}");
        foreach ($branches as $b) {
            $this->line("   #{$b->id} {$b->name}");
        }
        $this->line('লগইন (ফোন): মালিক '.self::OWNER_PHONE.' · ওয়্যারহাউস '.self::WAREHOUSE_PHONE.' · ম্যানেজার '.self::LADIES_MANAGER.' / '.self::MEN_MANAGER.' · ক্যাশিয়ার '.self::LADIES_CASHIER.' / '.self::MEN_CASHIER);
        if ($generated && ! $existing) {
            $this->warn("পাসওয়ার্ড (এখনই সেভ করুন, আর দেখানো হবে না): {$password}");
        } elseif (! $generated) {
            $this->info('পাসওয়ার্ড --password থেকে সেট হয়েছে।');
        } else {
            $this->line('পাসওয়ার্ড বদলায়নি।');
        }
        $this->line('এরপর বিক্রির ইতিহাস বানাতে: php artisan shop:demo-dolce');

        return self::SUCCESS;
    }

    private function ensureBranch(Shop $main, array $common, array $attrs, $featureIds, string $logo): Shop
    {
        $branch = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->where('name', $attrs['name'])->first();
        if (! $branch) {
            $branch = Shop::create($attrs + $common + [
                'parent_shop_id' => $main->id, 'owner_name' => $main->owner_name, 'staff_limit' => 10,
                'cash_balance' => 0, 'bank_balance' => 0,
            ]);
        }
        $branch->features()->sync($featureIds);
        $branch->update(['mobile_nav_items' => self::MOBILE_NAV]);
        $this->applyLogo($branch, $logo);

        return $branch;
    }

    private function staff(Shop $shop, string $name, string $phone, string $password, array $perms, float $maxDiscount = 0): void
    {
        $u = User::withoutGlobalScopes()->firstOrCreate(
            ['phone' => $phone],
            ['shop_id' => $shop->id, 'name' => $name, 'password' => Hash::make($password), 'role' => 'staff', 'permissions' => $perms, 'max_discount_percent' => $maxDiscount, 'lang' => 'bn']
        );
        if (! $u->wasRecentlyCreated) {
            $u->forceFill(['shop_id' => $shop->id, 'permissions' => $perms, 'max_discount_percent' => $maxDiscount])->save();
            if ($this->option('password')) {
                $u->forceFill(['password' => Hash::make($password)])->save();
            }
        }
    }

    /** the shop's own units; categories are created with the catalogue */
    /** each place's own payment accounts (feature payment_accounts); created once, never overwritten */
    private function ensureAccounts(Shop $shop, array $accounts): void
    {
        if (\App\Models\PaymentAccount::withoutGlobalScopes()->where('shop_id', $shop->id)->exists()) {
            return;
        }
        foreach ($accounts as $i => [$method, $name, $number]) {
            \App\Models\PaymentAccount::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'method' => $method, 'name' => $name, 'number' => $number, 'sort_order' => $i]);
        }
    }

    private function ensureLists(Shop $shop): void
    {
        Unit::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shop->id, 'name' => 'পিস'], ['name_en' => 'Piece', 'code' => 'pcs']);
        Unit::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shop->id, 'name' => 'সেট'], ['name_en' => 'Set', 'code' => 'set']);
    }

    /** the warehouse owns the master list; it is created with stock 0, goods come in through purchases (shop:demo-dolce) or by hand */
    private function seedCatalog(Shop $warehouse): void
    {
        $unit = Unit::withoutGlobalScopes()->where('shop_id', $warehouse->id)->where('name', 'পিস')->value('id');
        foreach (self::catalog() as [$dept, $cat, $catEmoji, $code, $name, $brand, $emoji, $cost, $price, $sizes, $colours]) {
            $category = ProductCategory::withoutGlobalScopes()->firstOrCreate(['shop_id' => $warehouse->id, 'name' => $cat], ['name_en' => $cat, 'emoji' => $catEmoji]);
            $product = Product::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                ['shop_id' => $warehouse->id, 'barcode' => $code],
                ['name' => $name, 'name_en' => $name, 'company' => $brand, 'emoji' => $emoji, 'category_id' => $category->id, 'unit_id' => $unit,
                    'cost' => $cost, 'price' => $price, 'wholesale_price' => (int) (round($price * 0.82 / 10) * 10), 'wholesale_moq' => 6, 'reorder_point' => 2, 'deleted_at' => null]
            );
            foreach ($colours as $colour) {
                foreach ($sizes as $size) {
                    ProductVariant::withoutGlobalScopes()->withTrashed()->updateOrCreate(
                        ['shop_id' => $warehouse->id, 'product_id' => $product->id, 'size' => $size, 'color' => $colour],
                        ['barcode' => self::variantBarcode($code, $colour, $size), 'price' => $price, 'cost' => $cost, 'deleted_at' => null]
                    );
                }
            }
        }
    }

    public static function variantBarcode(string $code, string $colour, string $size): string
    {
        return $code.'-'.(self::COLOUR_CODES[$colour] ?? Str::upper(Str::limit(Str::ascii($colour), 3, ''))).'-'.Str::upper(Str::ascii($size));
    }

    /** copies the bundled logo into public storage once and points the shop at it */
    private function applyLogo(Shop $shop, string $file): void
    {
        $target = 'shop-logos/dolce-'.pathinfo($file, PATHINFO_FILENAME).'.png';
        if (! Storage::disk('public')->exists($target)) {
            $source = database_path('seeders/assets/dolce/'.$file);
            if (! is_file($source)) {
                return;
            }
            Storage::disk('public')->put($target, file_get_contents($source));
        }
        if ($shop->logo_path !== $target) {
            $shop->update(['logo_path' => $target]);
        }
    }

    private function rollback(): int
    {
        $main = Shop::withoutGlobalScopes()->where('phone', self::OWNER_PHONE)->first();
        if (! $main) {
            $this->info('DOLCE ডেমো পাওয়া যায়নি — করার কিছু নেই।');

            return self::SUCCESS;
        }
        $ids = array_merge([$main->id], Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->pluck('id')->all());
        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count();
        if ($sales > 0) {
            $this->error("রোলব্যাক বন্ধ — {$sales}টা বিক্রি আছে। আগে: php artisan shop:demo-dolce --clear --wipe-only, তারপর আবার --rollback।");

            return self::FAILURE;
        }
        DB::transaction(function () use ($ids) {
            ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->forceDelete();
            Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->forceDelete();
            ProductCategory::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            Supplier::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            Unit::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            User::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            DB::table('shop_features')->whereIn('shop_id', $ids)->delete();
            Shop::withoutGlobalScopes()->whereIn('id', $ids)->delete();
        });
        $this->info('✅ DOLCE ডেমো অ্যাকাউন্ট মুছে ফেলা হয়েছে।');

        return self::SUCCESS;
    }
}
