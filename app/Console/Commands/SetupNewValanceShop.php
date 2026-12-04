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
use App\Models\ShoeRestockLog;
use App\Models\ShoeVoidedStock;
use App\Models\Unit;
use App\Models\User;
use App\Support\CatalogSync;
use App\Support\ShopProvisioner;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * New Valance — a new shoe-counter client (2026-12-04): a head-office shop (the owner's login, central accounts) plus TWO counters (branches) that sell
 * from ONE shared stock, exactly the way Baby Park & Liberty does (shared_catalog + shared_stock_pool on the main shop, branch copies linked by
 * master_product_id). Everything new for this account hangs on the `shoe_quick` feature, which only this shop and its two branches get.
 *
 * Names are never hard-coded: three optional arguments (main shop, branch 1, branch 2); without them the placeholders "New Valance",
 * "New Valance Branch 1", "New Valance Branch 2" are used. The text printed on the barcode label is its own setting (shops.label_header, editable in the
 * admin panel and in the shop's own Settings > Receipt/Label page); it starts as the main shop's name (or --label-name).
 *
 * Safe to re-run: the main shop is found by the owner's phone, its branches by parent id (the first two, in order). A re-run only tops up what is missing
 * (features added, never removed; a name changes only when you give it again; the password only when --password is given). --dry-run previews only.
 * --rollback removes the account and its data (refuses if a sale exists).
 *
 *   php artisan shop:setup-newvalance "Valance" "Valance Mirpur" "Valance Uttara" --label-name="VALANCE" --phone=01XXXXXXXXX --password=...
 */
class SetupNewValanceShop extends Command
{
    protected $signature = 'shop:setup-newvalance {main? : the main shop name} {branch1? : counter 1 name} {branch2? : counter 2 name}
        {--label-name= : the text printed on the barcode label as the shop name (default: the main shop name)}
        {--phone=01900777001 : the owner\'s login phone}
        {--owner-name=Owner}
        {--password= : the owner\'s password (default: a random one, shown once)}
        {--dry-run} {--rollback}';

    protected $description = 'Idempotent New Valance shoe-counter account: head office + 2 counters on one shared stock, shoe_quick switch on. Names are arguments. --dry-run previews only. --rollback removes it (refuses if any sale exists).';

    private const PLACEHOLDER_MAIN = 'New Valance';

    private const PLACEHOLDER_B1 = 'New Valance Branch 1';

    private const PLACEHOLDER_B2 = 'New Valance Branch 2';

    /** granted to the main shop AND both branches */
    private const FEATURE_KEYS = [
        'memo_print', 'memo_whatsapp', 'reports', 'expenses', 'accounts', 'export', 'barcode_printing', 'purchases', 'returns', 'damages',
        'stock_count', 'product_variants', 'activity_log', 'suppliers', 'low_stock_alerts', 'cashier_management', 'shoe_quick',
    ];

    /** the main shop only — the pool and the catalog sync are main-shop-only by the app's convention (Baby Park) */
    private const MAIN_ONLY_FEATURES = ['shared_catalog', 'shared_stock_pool'];

    // NOT granted on purpose: article_series (it writes the cost into the barcode as a cost code) — this shop's labels must never carry a cost.

    public const CATEGORIES = [['Ladies', 'মহিলা', '👠'], ['Gents', 'পুরুষ', '👞'], ['Baby', 'বাচ্চা', '👟'], ['Accessories', 'এক্সেসরিজ', '👜']];

    /** the colour chips (the app stores the full name; the screen shows the short form the client uses) */
    public const COLORS = ['Black', 'Brown', 'White', 'Beige', 'Gold', 'Rose', 'Red', 'Silver', 'Pink', 'Khaki', 'Mustard', 'Green', 'Purple', 'Blue'];

    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback();
        }

        $phone = (string) $this->option('phone');
        $existing = Shop::withoutGlobalScopes()->where('phone', $phone)->first();
        $branches = $existing ? Shop::withoutGlobalScopes()->where('parent_shop_id', $existing->id)->orderBy('id')->get() : collect();
        $mainName = $this->argument('main') ?: ($existing?->name ?? self::PLACEHOLDER_MAIN);
        $b1Name = $this->argument('branch1') ?: ($branches[0]->name ?? self::PLACEHOLDER_B1);
        $b2Name = $this->argument('branch2') ?: ($branches[1]->name ?? self::PLACEHOLDER_B2);
        $labelName = $this->option('label-name') ?: null;

        $this->info('--- New Valance (জুতার কাউন্টার) সেটআপ ---');
        $this->line('প্রধান শপ (হেড অফিস): '.$mainName.($existing ? " — আগেই আছে (ID {$existing->id})" : ' — নতুন'));
        $this->line('কাউন্টার ১: '.$b1Name.(isset($branches[0]) ? " — আগেই আছে (ID {$branches[0]->id})" : ' — নতুন'));
        $this->line('কাউন্টার ২: '.$b2Name.(isset($branches[1]) ? " — আগেই আছে (ID {$branches[1]->id})" : ' — নতুন'));
        $this->line('বারকোড লেবেলে শপের নাম: '.($labelName ?: ($existing?->label_header ?: $mainName)));
        $this->line('লগইন ফোন: '.$phone);
        $this->line('ফিচার (তিন শপেই): '.implode(', ', self::FEATURE_KEYS).' · শুধু প্রধান শপে: '.implode(', ', self::MAIN_ONLY_FEATURES));
        if (! $this->argument('main')) {
            $this->warn('নাম দেননি — '.self::PLACEHOLDER_MAIN.' / '.self::PLACEHOLDER_B1.' / '.self::PLACEHOLDER_B2.' বসবে। পরে নাম বদলাতে: Admin > Shops > Edit, অথবা এই কমান্ড আবার নতুন নাম দিয়ে চালান।');
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি।');

            return self::SUCCESS;
        }

        $password = $this->option('password') ?: Str::password(12, symbols: false);
        $passwordGenerated = ! $this->option('password');

        [$main, $b1, $b2] = DB::transaction(function () use ($existing, $branches, $mainName, $b1Name, $b2Name, $labelName, $phone, $password) {
            (new FeatureSeeder)->run();
            BusinessType::updateOrCreate(['slug' => 'footwear'], array_merge(config('business_types.footwear'), ['is_active' => true]));

            $mainFeatureIds = Feature::whereIn('key', array_merge(self::FEATURE_KEYS, self::MAIN_ONLY_FEATURES))->pluck('id');
            $branchFeatureIds = Feature::whereIn('key', self::FEATURE_KEYS)->pluck('id');

            if ($existing) {
                $main = $existing;
                $main->features()->syncWithoutDetaching($mainFeatureIds);
                $updates = [];
                if ($this->argument('main') && $this->argument('main') !== $main->name) {
                    $updates['name'] = $this->argument('main');
                    $updates['name_en'] = $this->argument('main');
                }
                if ($labelName) {
                    $updates['label_header'] = $labelName;
                }
                if ($this->option('password')) {
                    User::where('shop_id', $main->id)->where('role', 'owner')->update(['password' => bcrypt($this->option('password'))]);
                }
                $main->update($updates + [
                    'default_variant_sizes' => $main->default_variant_sizes ?: implode(',', range(1, 50)),
                    'default_variant_colors' => $main->default_variant_colors ?: implode(', ', self::COLORS),
                ]);
            } else {
                $main = ShopProvisioner::provision(
                    [
                        'name' => $mainName,
                        'name_en' => $mainName,
                        'phone' => $phone,
                        'owner_name' => $this->option('owner-name'),
                        'business_type_id' => BusinessType::where('slug', 'footwear')->value('id'),
                        'sales_mode' => 'both',
                        'lang' => 'bn',
                        'plan' => 'monthly',
                        'account_type' => 'paid', // a demo account is never pooled (CatalogSync / Product::validBranchCopyIds skip demos)
                        'status' => 'active',
                        'subscription_start' => now()->toDateString(),
                        'subscription_expiry' => now()->addDays(30)->toDateString(),
                        'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0,
                        'vat_mode' => 'none', 'invoice_counter' => 1000,
                        'is_head_office' => true, // central accounts only — the two counters do the selling (a head office never rings a sale)
                        'label_header' => $labelName ?: $mainName,
                        'default_variant_sizes' => implode(',', range(1, 50)),
                        'default_variant_colors' => implode(', ', self::COLORS),
                        'onboarded_at' => now(),
                    ],
                    $this->option('owner-name'), $phone, null, $password,
                    array_merge(self::FEATURE_KEYS, self::MAIN_ONLY_FEATURES)
                );
            }

            // the footwear type's generic starter categories would sit beside the four real ones as dead weight — a brand-new shop only
            if (! $existing) {
                ProductCategory::withoutGlobalScopes()->where('shop_id', $main->id)->delete();
            }
            foreach (self::CATEGORIES as [$name, $bn, $emoji]) {
                ProductCategory::withoutGlobalScopes()->updateOrCreate(['shop_id' => $main->id, 'name' => $name], ['name_en' => $name, 'emoji' => $emoji, 'parent_id' => null]);
            }
            Unit::withoutGlobalScopes()->updateOrCreate(['shop_id' => $main->id, 'name' => 'জোড়া'], ['name_en' => 'Pair', 'code' => 'pair']);

            $made = [];
            foreach ([[0, $b1Name, 'কাউন্টার ১'], [1, $b2Name, 'কাউন্টার ২']] as [$i, $name, $area]) {
                $branch = $branches[$i] ?? null;
                if ($branch) {
                    $branch->features()->syncWithoutDetaching($branchFeatureIds);
                    if ($this->argument('branch'.($i + 1)) && $name !== $branch->name) {
                        $branch->update(['name' => $name, 'name_en' => $name]);
                    }
                } else {
                    // mirrors Admin\ShopController::createBranch() and SetupBabyPark: a branch has no owner user of its own — the one owner switches
                    $branch = Shop::create([
                        'name' => $name,
                        'name_en' => $name,
                        'phone' => 'PENDING-'.Str::random(8), // shops.phone is NOT NULL + unique; replace from Admin > Shops > Edit if the counter has its own number
                        'area' => $area,
                        'parent_shop_id' => $main->id,
                        'business_type_id' => $main->business_type_id,
                        'owner_name' => $main->owner_name,
                        'sales_mode' => $main->sales_mode,
                        'lang' => $main->lang,
                        'plan' => $main->plan,
                        'account_type' => 'paid',
                        'status' => 'active',
                        'subscription_start' => $main->subscription_start,
                        'subscription_expiry' => $main->subscription_expiry,
                        'vat_mode' => $main->vat_mode,
                        'invoice_counter' => 1000,
                        'onboarded_at' => now(),
                    ]);
                    $branch->features()->sync($branchFeatureIds);
                }
                CatalogSync::syncToBranch($main, $branch); // categories + units (and any article) the counter does not have yet
                $made[] = $branch;
            }

            return [$main, $made[0], $made[1]];
        });

        $this->newLine();
        $this->info('✅ New Valance সেটআপ সম্পন্ন।');
        $this->line("প্রধান শপ (হেড অফিস) ID {$main->id}: {$main->name}");
        $this->line("কাউন্টার ১ ID {$b1->id}: {$b1->name}   ·   কাউন্টার ২ ID {$b2->id}: {$b2->name}");
        $this->line('বারকোড লেবেলের নাম: '.$main->fresh()->labelHeader());
        $this->line('লগইন ফোন: '.$phone);
        if ($passwordGenerated && ! $existing) {
            $this->warn("পাসওয়ার্ড (এখনই সেভ করুন, আর দেখানো হবে না): {$password}");
        } elseif ($this->option('password')) {
            $this->info('পাসওয়ার্ড দেওয়া অপশন থেকে সেট হয়েছে।');
        } else {
            $this->line('পাসওয়ার্ড বদলায়নি — আগেরটাই চালু।');
        }

        return self::SUCCESS;
    }

    private function rollback(): int
    {
        $main = Shop::withoutGlobalScopes()->where('phone', (string) $this->option('phone'))->first();
        if (! $main) {
            $this->info('কোনো New Valance শপ পাওয়া যায়নি — করার কিছু নেই।');

            return self::SUCCESS;
        }
        $ids = array_merge([$main->id], Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->pluck('id')->all());

        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count();
        if ($sales > 0) {
            $this->error("রোলব্যাক বন্ধ — {$sales}টা বিক্রি হয়ে গেছে।");

            return self::FAILURE;
        }

        DB::transaction(function () use ($ids) {
            ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->forceDelete();
            Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->forceDelete();
            ProductCategory::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            Unit::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            ShoeVoidedStock::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            ShoeRestockLog::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            ArticleSeriesCounter::whereIn('main_shop_id', $ids)->delete();
            User::withoutGlobalScopes()->whereIn('shop_id', $ids)->delete();
            foreach ($ids as $id) {
                Shop::withoutGlobalScopes()->find($id)?->features()->detach();
            }
            Shop::withoutGlobalScopes()->whereIn('id', array_reverse($ids))->delete();
        });

        $this->info('✅ New Valance শপ, দুই কাউন্টার ও তাদের সব ডেটা মুছে ফেলা হয়েছে।');

        return self::SUCCESS;
    }
}
