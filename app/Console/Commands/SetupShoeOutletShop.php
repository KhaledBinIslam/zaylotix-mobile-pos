<?php

namespace App\Console\Commands;

use App\Models\BusinessType;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\ProductCategory;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Support\ShopProvisioner;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A shoe shop that is New Valance in everything but its shape: ONE outlet — no head office, no counters, no shared stock — and a light theme in light
 * yellow and white (`shoe_theme_yellow`). Made for "New Balance" (2026-12-14). The one login sells, adds articles, keeps stock and reads every report.
 *
 * Safe to re-run: the shop is found by the owner's phone. A re-run only tops up what is missing (features added, never removed; the password only when
 * --password is given). A phone that belongs to a shop with another name, or to a shop with counters, is refused. --dry-run previews only.
 * No demo products or sales are created: it starts empty, ready for real stock.
 *
 *   php artisan shop:setup-shoe-outlet "New Balance" --phone=01XXXXXXXXX --password=...
 */
class SetupShoeOutletShop extends Command
{
    protected $signature = 'shop:setup-shoe-outlet {name : the shop name}
        {--phone= : the owner\'s login phone (required)}
        {--owner-name=Owner}
        {--label-name= : the text printed on the barcode label as the shop name (default: the shop name)}
        {--password= : the owner\'s password (default: a random one, shown once)}
        {--no-due : the shop never sells on due — the due module is hidden and a part-paid sale is refused}
        {--tailored : New Balance\'s own set — orange theme, clean screens, cash/bank/card/Nagad, free price, khata sales profit, big 50x30 sticker, article letters, sales by counter}
        {--counters= : staff logins to make for the counters, comma separated, e.g. "Counter 1,Counter 2" (a name that already exists is left as it is)}
        {--dry-run}';

    protected $description = 'Idempotent single-outlet shoe shop (like New Valance, without head office or counters), light yellow theme. --dry-run previews only.';

    public const THEME_FEATURE = 'shoe_theme_yellow';

    /** the Daily Khata as a button on the dashboard and the sidebar, not only under More (the owner asked for it, 2026-12-15) */
    public const KHATA_FEATURE = 'shoe_daily_khata';

    /** only with --no-due: this shop sells for cash / mobile money, never on due (New Balance, 2026-12-15) */
    public const NO_DUE_FEATURE = 'no_due_sales';

    /** only with --tailored (New Balance's list of 2026-12-16) */
    public const TAILORED_FEATURES = [
        'shoe_theme_orange', 'shoe_clean_pos', 'pay_bank_card', 'shoe_free_price', 'khata_sale_profit', 'shoe_label_big', 'shoe_article_prefix', 'shoe_staff_sales', 'shoe_strict_search', 'shoe_free_sizes',
    ];

    /** what a counter login may open: sell, see bills, look up stock, take a return */
    public const COUNTER_PERMISSIONS = ['pos', 'sales_history', 'stock', 'returns'];

    public function handle(): int
    {
        $name = trim((string) $this->argument('name'));
        $phone = trim((string) $this->option('phone'));
        if ($name === '' || ! preg_match('/^01\d{9}$/', $phone)) {
            $this->error('শপের নাম আর ১১ সংখ্যার ফোন নম্বর দিন (--phone=01XXXXXXXXX)।');

            return self::FAILURE;
        }

        $existing = Shop::withoutGlobalScopes()->where('phone', $phone)->first();
        if ($existing && $existing->name !== $name) {
            $this->error("এই ফোন নম্বরে অন্য একটা শপ আছে: {$existing->name} (ID {$existing->id}) — কিছু বদলানো হয়নি।");

            return self::FAILURE;
        }
        if ($existing && ($existing->parent_shop_id || $existing->is_head_office || Shop::withoutGlobalScopes()->where('parent_shop_id', $existing->id)->exists())) {
            $this->error("{$existing->name} (ID {$existing->id}) একক দোকান নয় — কিছু বদলানো হয়নি।");

            return self::FAILURE;
        }
        if (! $existing && User::withoutGlobalScopes()->where('phone', $phone)->exists()) {
            $this->error('এই ফোন নম্বর দিয়ে আগে থেকেই একটা লগইন আছে — অন্য নম্বর দিন।');

            return self::FAILURE;
        }

        $featureKeys = array_merge(SetupNewValanceShop::FEATURE_KEYS, [self::THEME_FEATURE, self::KHATA_FEATURE]);
        if ($this->option('no-due')) {
            $featureKeys[] = self::NO_DUE_FEATURE;
        }
        if ($this->option('tailored')) {
            $featureKeys = array_merge($featureKeys, self::TAILORED_FEATURES);
        }
        $counters = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('counters'))), fn ($n) => $n !== ''));
        // switching the due module off would hide money somebody still owes, so it is refused while any is outstanding
        if ($this->option('no-due') && $existing && Customer::withoutGlobalScopes()->where('shop_id', $existing->id)->where('due', '>', 0)->exists()) {
            $this->error("{$existing->name} (ID {$existing->id}) তে এখনো বাকি আছে — আগে বাকি আদায়/মিটমাট করুন। কিছু বদলানো হয়নি।");

            return self::FAILURE;
        }
        $labelName = $this->option('label-name') ?: null;

        $this->info("--- {$name}: একক জুতার দোকান ---");
        $this->line('শপ: '.$name.($existing ? " — আগেই আছে (ID {$existing->id})" : ' — নতুন'));
        $this->line('লগইন ফোন: '.$phone);
        $this->line('বারকোড লেবেলে শপের নাম: '.($labelName ?: ($existing?->label_header ?: $name)));
        $this->line('ফিচার: '.implode(', ', $featureKeys));
        if ($this->option('tailored')) {
            $this->line('বারকোড স্টিকারের সাইজ: ৫০ × ৩০ মিমি');
        }
        if ($counters) {
            $this->line('কাউন্টার লগইন: '.implode(', ', $counters));
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি।');

            return self::SUCCESS;
        }

        $password = $this->option('password') ?: Str::password(12, symbols: false);

        $shop = DB::transaction(function () use ($existing, $name, $phone, $labelName, $password, $featureKeys) {
            (new FeatureSeeder)->run();
            BusinessType::updateOrCreate(['slug' => 'footwear'], array_merge(config('business_types.footwear'), ['is_active' => true]));

            if ($existing) {
                $shop = $existing;
                $shop->features()->syncWithoutDetaching(Feature::whereIn('key', $featureKeys)->pluck('id'));
                if ($labelName) {
                    $shop->update(['label_header' => $labelName]);
                }
                if ($this->option('password')) {
                    User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->update(['password' => bcrypt($password)]);
                }
            } else {
                $shop = ShopProvisioner::provision(
                    [
                        'name' => $name,
                        'name_en' => $name,
                        'phone' => $phone,
                        'owner_name' => $this->option('owner-name'),
                        'business_type_id' => BusinessType::where('slug', 'footwear')->value('id'),
                        'sales_mode' => 'both',
                        'lang' => 'bn',
                        'plan' => 'monthly',
                        'account_type' => 'paid',
                        'status' => 'active',
                        'subscription_start' => now()->toDateString(),
                        'subscription_expiry' => now()->addDays(30)->toDateString(),
                        'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0,
                        'vat_mode' => 'none', 'invoice_counter' => 1000,
                        'label_header' => $labelName ?: $name,
                        'default_variant_sizes' => implode(',', range(1, 50)),
                        'default_variant_colors' => implode(', ', SetupNewValanceShop::COLORS),
                        'onboarded_at' => now(),
                    ],
                    $this->option('owner-name'), $phone, null, $password, $featureKeys
                );
                // the footwear type's generic starter categories would sit beside the four real ones as dead weight — a brand-new shop only
                ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();
            }

            foreach (SetupNewValanceShop::CATEGORIES as [$category, $bn, $emoji]) {
                ProductCategory::withoutGlobalScopes()->updateOrCreate(['shop_id' => $shop->id, 'name' => $category], ['name_en' => $category, 'emoji' => $emoji, 'parent_id' => null]);
            }
            Unit::withoutGlobalScopes()->updateOrCreate(['shop_id' => $shop->id, 'name' => 'জোড়া'], ['name_en' => 'Pair', 'code' => 'pair']);
            if ($this->option('tailored')) {
                $shop->update(['label_settings' => array_merge($shop->label_settings ?? [], ['size' => 'custom', 'custom_width_mm' => 50, 'custom_height_mm' => 30])]);
            }

            return $shop;
        });
        $logins = $this->makeCounterLogins($shop, $counters);

        $this->newLine();
        $this->info("✅ {$shop->name} তৈরি আছে — ID {$shop->id}।");
        $this->line('বারকোড লেবেলের নাম: '.$shop->fresh()->labelHeader());
        $this->line('লগইন ফোন: '.$phone);
        if (! $existing && ! $this->option('password')) {
            $this->warn("পাসওয়ার্ড (এখনই সেভ করুন, আর দেখানো হবে না): {$password}");
        } elseif ($this->option('password')) {
            $this->info('পাসওয়ার্ড দেওয়া অপশন থেকে সেট হয়েছে।');
        } else {
            $this->line('পাসওয়ার্ড বদলায়নি — আগেরটাই চালু।');
        }

        foreach ($logins as $login) {
            $this->warn($login);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $names
     * @return list<string> one line per counter, for the console
     */
    private function makeCounterLogins(Shop $shop, array $names): array
    {
        $lines = [];
        foreach ($names as $name) {
            $staff = User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'staff')->where('name', $name)->first();
            if ($staff) {
                $lines[] = "{$name}: আগেই আছে — লগইন {$staff->phone}, পাসওয়ার্ড বদলায়নি।";

                continue;
            }
            // a login number that cannot be anybody's real phone (no operator has 010), the owner can change it on the Staff page
            $n = 1;
            do {
                $phone = '010'.str_pad((string) $shop->id, 6, '0', STR_PAD_LEFT).str_pad((string) $n++, 2, '0', STR_PAD_LEFT);
            } while (User::withoutGlobalScopes()->where('phone', $phone)->exists());
            $password = (string) random_int(100000, 999999);
            User::create([
                'shop_id' => $shop->id, 'name' => $name, 'phone' => $phone, 'password' => $password,
                'role' => 'staff', 'permissions' => self::COUNTER_PERMISSIONS, 'lang' => $shop->lang,
            ]);
            $lines[] = "{$name}: লগইন {$phone} · পাসওয়ার্ড {$password} (এখনই সেভ করুন, আর দেখানো হবে না)";
        }

        return $lines;
    }
}
