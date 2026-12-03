<?php

namespace App\Console\Commands;

use App\Models\ArticleSeriesCounter;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Support\ArticleSerial;
use App\Support\DemoArticleCatalog;
use App\Support\ShopProvisioner;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Roxie — a prospective client's shoe-shop demo (2026-12-03). Khaled: "roxie er jonno ... ekta demo account banao,
 * oder hocche juta'r dokan, article ase, color size dia juta tulo, category sub category thakbe" — colours Black /
 * Chocolate / White, sizes 39-44, and the three lines "Roxie Slipper", "Roxie Shoes", "Chelsea"; login phone
 * 01855425651, owner Rijowan Roxie.
 *
 * What it builds, all through what the app already has (no new module, nothing special-cased):
 *  - a footwear shop, account_type = demo, with the article workflow (article_series: the one-screen "new article"
 *    form that takes colours + sizes and writes colour x size variants with scannable barcodes) and
 *    sub_categories (category -> sub-category, two levels);
 *  - the three lines as top-level categories, each with a few sub-categories, and sample articles in every
 *    sub-category — each article in all three colours and all six sizes — through DemoArticleCatalog, the same
 *    helper the clothing demo uses;
 *  - the shop's own settings so that the very first article the prospect types works: colours and sizes pre-set for
 *    the stock grid, short colour codes, and a COMPLETE cost-code letter map (the article form refuses a cost whose
 *    digits have no letter yet — a stranger trying the demo with a cost of 1200 would hit that wall in a minute);
 *  - the serial counters moved past the sample articles, so a new article never lands on a sample one's number.
 *
 * Sub-category names, article numbers, costs and prices are SAMPLE data picked here — the prospect gave only the
 * three line names, the colours and the sizes. No sales, customers or other history are invented.
 *
 * Safe to re-run: the shop is found by the owner's phone; a re-run only tops up what is missing (features are added,
 * never removed; a password is changed only when --password is given). --dry-run previews only. --rollback removes
 * the shop and its data (refuses if a sale exists).
 */
class SetupRoxieShop extends Command
{
    protected $signature = 'shop:setup-roxie {--dry-run} {--password=} {--articles=3} {--qty=6} {--rollback}';

    protected $description = 'Idempotent demo shoe shop for Roxie (article-wise colour x size stock, category -> sub-category). --dry-run previews only. --rollback removes it (refuses if any sale exists).';

    private const OWNER_PHONE = '01855425651';

    private const OWNER_NAME = 'Rijowan Roxie';

    private const SHOP_NAME = 'Roxie';

    /** the demo-account convention used for every prospect's login (Standard, the demo shops) */
    private const DEFAULT_PASSWORD = '123456';

    private const COLORS = ['Black', 'Chocolate', 'White'];

    private const SIZES = ['39', '40', '41', '42', '43', '44'];

    private const FEATURE_KEYS = [
        'memo_whatsapp', 'memo_print', 'reports', 'expenses', 'accounts', 'export', 'barcode_printing',
        'purchases', 'returns', 'damages', 'stock_count', 'product_variants', 'activity_log', 'suppliers',
        'low_stock_alerts', 'cashier_management',
        'article_series', // the one-screen article entry: category + serial + cost + colours + sizes
        'sub_categories', // category -> sub-category
    ];

    /**
     * line (top-level category) => [emoji, [sub-category => [emoji, article code, serial band, cost, price]]].
     * Two sub-categories may share an article code — each sits in its own serial band (SL-10001.. and SL-20001..),
     * which is how a shoe shop reads the kind of shoe off the number (ArticleSerial's band design).
     */
    private const TREE = [
        'Roxie Slipper' => ['🩴', [
            'Flat Slipper' => ['🩴', 'SL', 10001, 350, 650],
            'Sandal' => ['👡', 'SL', 20001, 450, 850],
        ]],
        'Roxie Shoes' => ['👞', [
            'Formal Shoes' => ['👞', 'SH', 10001, 1100, 2100],
            'Casual Shoes' => ['👟', 'SH', 20001, 900, 1750],
            'Loafer' => ['🥿', 'SH', 30001, 950, 1850],
        ]],
        'Chelsea' => ['🥾', [
            'Leather Chelsea' => ['🥾', 'CH', 10001, 1500, 2800],
            'Suede Chelsea' => ['🥾', 'CH', 20001, 1350, 2500],
        ]],
    ];

    /** short colour codes for the article form's barcode segment (same style the colour-code settings page writes) */
    private const COLOR_CODES = ['Black' => 'BLK', 'Chocolate' => 'CHO', 'White' => 'WHT'];

    /** the digits the app already maps by default (0 1 3 4 5 6) plus 2 7 8 9, so every cost can be encoded; never Z (it ends every cost code) */
    private const EXTRA_COST_CODE_DIGITS = ['2' => 'A', '7' => 'T', '8' => 'L', '9' => 'K'];

    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback();
        }

        $articles = max(1, (int) $this->option('articles'));
        $qty = max(0, (float) $this->option('qty'));
        $existing = Shop::withoutGlobalScopes()->where('phone', self::OWNER_PHONE)->first();
        $leafCount = array_sum(array_map(fn ($line) => count($line[1]), self::TREE));
        $perArticle = count(self::COLORS) * count(self::SIZES);

        $this->info('--- Roxie (জুতার দোকান, ডেমো) সেটআপ ---');
        $this->line('Shop: '.($existing ? "আগেই আছে (ID {$existing->id})" : 'নতুন তৈরি হবে (ফোন: '.self::OWNER_PHONE.', মালিক: '.self::OWNER_NAME.')'));
        $this->line('ফিচার: '.implode(', ', self::FEATURE_KEYS));
        $this->line('রঙ: '.implode(', ', self::COLORS).' · সাইজ: '.self::SIZES[0].'–'.self::SIZES[count(self::SIZES) - 1]);
        foreach (self::TREE as $line => [, $children]) {
            $this->line("  {$line} → ".implode(', ', array_keys($children)));
        }
        $this->line('প্রতি সাব-ক্যাটাগরিতে '.$articles.'টা আর্টিকেল, প্রতিটায় '.$perArticle.'টা ভ্যারিয়েন্ট (রঙ × সাইজ), প্রতি ভ্যারিয়েন্টে স্টক '.$qty
            .' — মোট '.($leafCount * $articles).'টা আর্টিকেল, '.($leafCount * $articles * $perArticle).'টা ভ্যারিয়েন্ট');

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি। ঠিক থাকলে --dry-run ছাড়া আবার চালান।');

            return self::SUCCESS;
        }

        $password = $this->option('password') ?: self::DEFAULT_PASSWORD;
        $shopWasCreated = ! $existing;

        $shop = DB::transaction(function () use ($existing, $password, $articles, $qty) {
            // every Feature row this command grants must exist on this environment (same defensive re-seed as the other setups)
            (new FeatureSeeder)->run();

            BusinessType::updateOrCreate(
                ['slug' => 'footwear'],
                array_merge(config('business_types.footwear'), ['is_active' => true])
            );

            if ($existing) {
                $shop = $existing;
                // added, never removed — a feature switched on for the prospect from the admin panel must survive a re-run
                $shop->features()->syncWithoutDetaching(Feature::whereIn('key', self::FEATURE_KEYS)->pluck('id'));
                $shop->update([
                    'owner_name' => $shop->owner_name ?: self::OWNER_NAME,
                    'default_variant_sizes' => $shop->default_variant_sizes ?? implode(',', self::SIZES),
                    'default_variant_colors' => $shop->default_variant_colors ?? implode(', ', self::COLORS),
                    'color_code_map' => $shop->color_code_map ?: self::COLOR_CODES,
                    'cost_code_digit_map' => $shop->cost_code_digit_map ?: $this->costCodeDigits(),
                ]);
                // an explicitly GIVEN password on a re-run is a deliberate reset; otherwise the login is left alone
                if ($this->option('password')) {
                    User::where('shop_id', $shop->id)->where('role', 'owner')->update(['password' => bcrypt($this->option('password'))]);
                }
            } else {
                $shop = ShopProvisioner::provision(
                    [
                        'name' => self::SHOP_NAME,
                        'name_en' => self::SHOP_NAME,
                        'phone' => self::OWNER_PHONE,
                        'owner_name' => self::OWNER_NAME,
                        'business_type_id' => BusinessType::where('slug', 'footwear')->value('id'),
                        'sales_mode' => 'both',
                        'lang' => 'bn',
                        'plan' => 'monthly',
                        'account_type' => 'demo',
                        'status' => 'active',
                        'subscription_start' => now()->toDateString(),
                        'subscription_expiry' => now()->addDays(60)->toDateString(),
                        'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0,
                        'vat_mode' => 'none', 'invoice_counter' => 1000,
                        'default_variant_sizes' => implode(',', self::SIZES),
                        'default_variant_colors' => implode(', ', self::COLORS),
                        'color_code_map' => self::COLOR_CODES,
                        'cost_code_digit_map' => $this->costCodeDigits(),
                        'onboarded_at' => now(),
                    ],
                    self::OWNER_NAME, self::OWNER_PHONE, null, $password, self::FEATURE_KEYS
                );

                // the footwear type's generic starter categories would sit beside the three lines as dead weight —
                // brand-new shop, nothing in them yet, safe to clear (the clothing demo does the same)
                ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();
            }

            $catalog = $this->seedCategories($shop);
            DemoArticleCatalog::seedInto($shop, $catalog, 'ROX', $articles, $qty);

            // shoes are sold by the pair, not "pcs" (Khaled: "jutar unit pcs na, jora") — the shared helper stamps পিস
            $pairUnitId = Unit::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'জোড়া')->value('id');
            if ($pairUnitId) {
                Product::withoutGlobalScopes()->where('shop_id', $shop->id)
                    ->whereIn('category_id', ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('name', array_keys($catalog))->pluck('id'))
                    ->update(['unit_id' => $pairUnitId]);
            }

            // The sample articles took SL-10001.. directly; move each serial counter past them so the next article the
            // prospect types (or a cleared serial box) can never land on a sample article's number.
            foreach (self::TREE as [, $children]) {
                foreach ($children as [, $code, $band]) {
                    ArticleSerial::bumpFloor($shop, $code, $band + $articles, $band);
                }
            }

            return $shop;
        });

        $this->newLine();
        $this->info('✅ Roxie ডেমো সেটআপ সম্পন্ন।');
        $this->line("Shop ID: {$shop->id} · লগইন ফোন: ".self::OWNER_PHONE.' · মালিক: '.self::OWNER_NAME);
        $this->line('আর্টিকেল: '.Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count()
            .' · ভ্যারিয়েন্ট (রঙ × সাইজ): '.ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count()
            .' · ক্যাটাগরি/সাব-ক্যাটাগরি: '.ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        if ($shopWasCreated) {
            $this->warn('পাসওয়ার্ড: '.$password.' (ডেমো একাউন্ট — মেয়াদ '.\Illuminate\Support\Carbon::parse($shop->subscription_expiry)->toDateString().' পর্যন্ত)');
        } elseif ($this->option('password')) {
            $this->info('পাসওয়ার্ড দেওয়া অপশন থেকে সেট হয়েছে।');
        } else {
            $this->line('পাসওয়ার্ড বদলায়নি — আগেরটাই চালু। বদলাতে চাইলে --password= দিয়ে চালান।');
        }

        return self::SUCCESS;
    }

    /**
     * Creates the lines and their sub-categories (parent_id set), and returns the DemoArticleCatalog catalog keyed by
     * SUB-category name — the helper finds the rows created here by (shop, name) and sets code / band / emoji on them,
     * leaving parent_id alone, so articles land in the sub-categories and a filter on the line includes them.
     *
     * @return array<string, array>
     */
    private function seedCategories(Shop $shop): array
    {
        $catalog = [];

        foreach (self::TREE as $lineName => [$lineEmoji, $children]) {
            $line = ProductCategory::withoutGlobalScopes()->updateOrCreate(
                ['shop_id' => $shop->id, 'name' => $lineName],
                ['name_en' => $lineName, 'emoji' => $lineEmoji, 'parent_id' => null]
            );

            foreach ($children as $childName => [$emoji, $code, $band, $cost, $price]) {
                ProductCategory::withoutGlobalScopes()->updateOrCreate(
                    ['shop_id' => $shop->id, 'name' => $childName],
                    ['name_en' => $childName, 'emoji' => $emoji, 'code' => $code, 'serial_start' => $band, 'parent_id' => $line->id]
                );
                $catalog[$childName] = [$emoji, $code, $band, self::SIZES, self::COLORS, $cost, $price];
            }
        }

        return $catalog;
    }

    /** @return array<int|string, string> */
    private function costCodeDigits(): array
    {
        return array_replace(Shop::COST_CODE_DIGIT_MAP_DEFAULTS, self::EXTRA_COST_CODE_DIGITS);
    }

    private function rollback(): int
    {
        $shop = Shop::withoutGlobalScopes()->where('phone', self::OWNER_PHONE)->first();
        if (! $shop) {
            $this->info('কোনো Roxie শপ পাওয়া যায়নি — করার কিছু নেই।');

            return self::SUCCESS;
        }

        $saleCount = Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count();
        if ($saleCount > 0) {
            $this->error("রোলব্যাক বন্ধ — {$saleCount}টা বিক্রি হয়ে গেছে।");

            return self::FAILURE;
        }

        DB::transaction(function () use ($shop) {
            ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->forceDelete();
            Product::withoutGlobalScopes()->where('shop_id', $shop->id)->forceDelete();
            ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();
            Unit::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();
            ArticleSeriesCounter::where('main_shop_id', $shop->id)->delete();
            User::where('shop_id', $shop->id)->delete();
            $shop->features()->detach();
            $shop->delete();
        });

        $this->info('✅ Roxie ডেমো শপ মুছে ফেলা হয়েছে।');

        return self::SUCCESS;
    }
}
