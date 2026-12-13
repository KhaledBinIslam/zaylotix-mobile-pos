<?php

namespace App\Console\Commands;

use App\Http\Controllers\App\BookingController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\PosController;
use App\Models\Booking;
use App\Models\BusinessType;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Support\IntakeLedger;
use App\Support\Jewellery;
use App\Support\ShopProvisioner;
use App\Support\Tenancy;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two demo accounts (Khaled, 2026-12-13): an ORNAMENTS shop (imitation / fashion jewellery sold by the piece, colour x size
 * stock, very large) and a JEWELLERY shop (gold and silver by ভরি / আনা / রতি, priced from the day's rate).
 * Both are found by the owner's phone. Stock is written only into an empty shop and sales only into a shop with none, so a
 * re-run never doubles or resets anything. Every name, price and gold rate here is SAMPLE data.
 */
class SetupJewelleryDemo extends Command
{
    protected $signature = 'shop:setup-jewellery-demo {--dry-run} {--no-sales} {--only= : ornaments|jewellery} {--password=123456}';

    protected $description = 'Demo accounts for an ornaments shop and a gold/silver jewellery shop, with a large stock and a few days of sales.';

    private const SHOPS = [
        'ornaments' => ['phone' => '01800000601', 'name' => 'Demo Ornaments (ডেমো অর্নামেন্টস)'],
        'jewellery' => ['phone' => '01800000602', 'name' => 'Demo Jewellers (ডেমো জুয়েলার্স)'],
    ];

    private const FEATURES = [
        'memo_print', 'memo_whatsapp', 'barcode_printing', 'returns', 'purchases', 'suppliers', 'damages', 'stock_count',
        'accounts', 'expenses', 'reports', 'export', 'cashier_management', 'advance_booking', 'quick_hold', 'mobile_drawer',
    ];

    private const EXTRA_FEATURES = ['ornaments' => ['product_variants', 'low_stock_alerts'], 'jewellery' => ['jewellery']];

    private const COLOR_CODES = ['Gold' => 'GLD', 'Silver' => 'SLV', 'Rose Gold' => 'RSG', 'Antique' => 'ANT'];

    private const STYLES = ['কুন্দন', 'স্টোন', 'পার্ল', 'মিনা', 'অ্যান্টিক', 'জয়পুরি', 'ডায়মন্ড কাট', 'ফ্লোরাল', 'টেম্পল', 'অক্সিডাইজড', 'ক্রিস্টাল', 'রাজস্থানি', 'ব্রাইডাল', 'ডেইলি'];

    /** ornaments: category => [emoji, code, noun, sizes, colours, cost, price] */
    private const ORNAMENTS = [
        'চুড়ি' => ['⭕', 'CH', 'চুড়ি সেট', ['2.4', '2.6', '2.8'], ['Gold', 'Silver', 'Rose Gold'], 180, 350],
        'বালা' => ['📿', 'BL', 'বালা জোড়া', ['2.4', '2.6', '2.8'], ['Gold', 'Silver', 'Antique'], 220, 420],
        'আংটি' => ['💍', 'RG', 'আংটি', ['14', '16', '18'], ['Gold', 'Silver', 'Rose Gold'], 60, 150],
        'নেকলেস সেট' => ['📿', 'NS', 'নেকলেস সেট', ['Free'], ['Gold', 'Silver', 'Antique'], 450, 950],
        'গলার হার' => ['📿', 'HR', 'হার', ['Free'], ['Gold', 'Silver', 'Antique'], 300, 650],
        'কানের দুল' => ['✨', 'ER', 'কানের দুল', ['Free'], ['Gold', 'Silver', 'Rose Gold'], 70, 160],
        'ঝুমকা' => ['🔔', 'JH', 'ঝুমকা', ['Free'], ['Gold', 'Silver', 'Antique'], 120, 260],
        'টিকলি' => ['👑', 'TK', 'টিকলি', ['Free'], ['Gold', 'Silver', 'Antique'], 100, 220],
        'নাকফুল' => ['🌼', 'NF', 'নাকফুল', ['Free'], ['Gold', 'Silver', 'Rose Gold'], 20, 60],
        'পায়েল' => ['🦶', 'PY', 'পায়েল জোড়া', ['Free'], ['Gold', 'Silver', 'Antique'], 130, 290],
        'ব্রেসলেট' => ['📿', 'BR', 'ব্রেসলেট', ['Free'], ['Gold', 'Silver', 'Rose Gold'], 110, 250],
        'লকেট ও চেইন' => ['🔗', 'LK', 'লকেট চেইন', ['Free'], ['Gold', 'Silver', 'Rose Gold'], 140, 320],
        'চুলের অলংকার' => ['🎀', 'HC', 'হেয়ার ক্লিপ', ['Free'], ['Gold', 'Silver', 'Rose Gold'], 50, 130],
        'টায়রা ও মুকুট' => ['👑', 'TR', 'টায়রা', ['Free'], ['Gold', 'Silver', 'Antique'], 260, 580],
        'কোমর বিছা' => ['➰', 'KB', 'কোমর বিছা', ['Free'], ['Gold', 'Silver', 'Antique'], 380, 800],
        'ব্রাইডাল সেট' => ['💎', 'BS', 'ব্রাইডাল সেট', ['Free'], ['Gold', 'Silver', 'Antique'], 1500, 3200],
    ];

    /** SAMPLE rates per vori, in taka — the shop types today's real rate on the first day */
    private const RATES = [
        'gold' => ['22' => 210000, '21' => 200000, '18' => 172000, 'sonaton' => 142000],
        'silver' => ['22' => 4500, '21' => 4300, '18' => 3700, 'sonaton' => 2800],
    ];

    /** jewellery: category => [emoji, metal, smallest anna, largest anna, fewest pieces, most pieces] */
    private const LINES = [
        'চেইন' => ['🔗', 'gold', 6, 24, 1, 4],
        'নেকলেস' => ['📿', 'gold', 16, 56, 1, 2],
        'ব্রাইডাল সেট' => ['👑', 'gold', 64, 160, 1, 1],
        'চুড়ি' => ['⭕', 'gold', 8, 16, 2, 6],
        'বালা' => ['📿', 'gold', 12, 32, 1, 3],
        'আংটি' => ['💍', 'gold', 2, 7, 2, 6],
        'কানের দুল' => ['✨', 'gold', 2, 8, 2, 6],
        'ঝুমকা' => ['🔔', 'gold', 6, 16, 1, 4],
        'টিকলি' => ['👑', 'gold', 4, 12, 1, 3],
        'নাকফুল' => ['🌼', 'gold', 0.5, 1.5, 8, 20],
        'লকেট' => ['🔶', 'gold', 2, 6, 2, 6],
        'ব্রেসলেট' => ['📿', 'gold', 6, 20, 1, 3],
        'পেনডেন্ট সেট' => ['💎', 'gold', 8, 24, 1, 3],
        'সীতাহার' => ['📿', 'gold', 32, 96, 1, 2],
        'রুপার পায়েল' => ['🦶', 'silver', 32, 96, 3, 10],
        'রুপার আংটি' => ['💍', 'silver', 3, 8, 5, 15],
        'রুপার ব্রেসলেট' => ['📿', 'silver', 16, 48, 3, 8],
        'রুপার চেইন' => ['🔗', 'silver', 16, 64, 3, 8],
        'রুপার শোপিস' => ['🏺', 'silver', 80, 320, 1, 3],
    ];

    private const PIECES_PER_LINE = 20;

    private User $owner;

    private int $shopId;

    /** @var array<int,string> */
    private array $problems = [];

    public function handle(): int
    {
        $only = $this->option('only');
        if ($only && ! isset(self::SHOPS[$only])) {
            $this->error('--only হবে ornaments অথবা jewellery');

            return self::FAILURE;
        }
        foreach ($only ? [$only] : array_keys(self::SHOPS) as $kind) {
            $this->setup($kind);
        }
        foreach ($this->problems as $p) {
            $this->warn('⚠ '.$p);
        }

        return $this->problems ? self::FAILURE : self::SUCCESS;
    }

    private function setup(string $kind): void
    {
        ['phone' => $phone, 'name' => $name] = self::SHOPS[$kind];
        $shop = Shop::withoutGlobalScopes()->where('phone', $phone)->first();
        $this->newLine();
        $this->info("--- {$name} · লগইন ফোন {$phone} ---");

        // the phone belongs to somebody's real shop: never touch it
        if ($shop && $shop->name !== $name) {
            $this->problems[] = "{$phone} নম্বরে অন্য একটা দোকান আছে ({$shop->name}) — কিছু করা হয়নি।";

            return;
        }
        $hasStock = $shop && Product::withoutGlobalScopes()->where('shop_id', $shop->id)->exists();
        $hasSales = $shop && Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->exists();
        $this->line('দোকান: '.($shop ? "আগেই আছে (ID {$shop->id})" : 'নতুন তৈরি হবে'));
        $this->line('স্টক: '.($hasStock ? 'আগেই পণ্য আছে, বদলাবে না' : ($kind === 'ornaments'
            ? count(self::ORNAMENTS).' ক্যাটাগরি, '.(count(self::ORNAMENTS) * count(self::STYLES)).'টা ডিজাইন, রঙ × সাইজ ভ্যারিয়েন্ট'
            : count(self::LINES).' ক্যাটাগরি, '.(count(self::LINES) * self::PIECES_PER_LINE).'টা ওজন-ভিত্তিক গয়না (সোনা ও রুপা), নমুনা দরসহ')));
        if ($this->option('dry-run')) {
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি।');

            return;
        }

        try {
            DB::transaction(function () use (&$shop, $kind, $name, $phone, $hasStock) {
                (new FeatureSeeder)->run();
                $features = array_merge(self::FEATURES, self::EXTRA_FEATURES[$kind]);
                if (! $shop) {
                    $shop = $this->createShop($name, $phone, $features);
                } else {
                    $shop->features()->syncWithoutDetaching(Feature::whereIn('key', $features)->pluck('id'));
                }
                $this->enter($shop);
                if (! $hasStock) {
                    $kind === 'ornaments' ? $this->seedOrnaments($shop) : $this->seedJewellery($shop);
                }
            });

            if (! $this->option('no-sales') && ! $hasSales) {
                $this->enter($shop);
                $this->seedHistory($kind);
            }

            $this->line('পণ্য: '.Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count()
                .' · ভ্যারিয়েন্ট: '.ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count()
                .' · মোট পিস: '.(int) Product::withoutGlobalScopes()->where('shop_id', $shop->id)->sum('stock')
                .' · বিক্রি: '.Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
            $this->info("✅ লগইন: {$phone} / {$this->option('password')}".($hasStock ? ' (দোকান আগে থেকে থাকলে পাসওয়ার্ড বদলানো হয়নি)' : ''));
        } finally {
            Carbon::setTestNow();
            Auth::guard('web')->forgetUser();
            Tenancy::clear();
        }
    }

    private function createShop(string $name, string $phone, array $features): Shop
    {
        $type = BusinessType::where('slug', 'general')->first()
            ?? BusinessType::create(['slug' => 'general', 'is_active' => true] + array_intersect_key(config('business_types.general'), ['label_bn' => 1, 'label_en' => 1]));

        $shop = ShopProvisioner::provision(
            [
                'name' => $name, 'name_en' => $name, 'phone' => $phone, 'owner_name' => 'Demo Owner',
                'business_type_id' => $type->id, 'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'monthly', 'account_type' => 'demo',
                'status' => 'active', 'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addDays(90)->toDateString(),
                'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'vat_mode' => 'none', 'invoice_counter' => 1000,
                'onboarded_at' => now(),
            ],
            'Demo Owner', $phone, null, (string) $this->option('password'), $features
        );
        // the general type's two starter categories would only sit empty beside the real ones
        ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();

        return $shop;
    }

    private function enter(Shop $shop): void
    {
        $this->shopId = $shop->id;
        $this->owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        Tenancy::forgetShopCache();
        Tenancy::set($shop->id);
        Auth::guard('web')->setUser($this->owner);
    }

    private function category(Shop $shop, string $name, string $emoji): ProductCategory
    {
        return ProductCategory::withoutGlobalScopes()->updateOrCreate(['shop_id' => $shop->id, 'name' => $name], ['name_en' => $name, 'emoji' => $emoji]);
    }

    /** "কুন্দন ঝুমকা" — never "ব্রাইডাল ব্রাইডাল সেট" */
    private function styled(string $style, string $noun): string
    {
        return (str_contains($noun, $style) ? 'রয়্যাল' : $style).' '.$noun;
    }

    private function seedOrnaments(Shop $shop): void
    {
        $unit = Unit::where('name', 'like', '%পিস%')->value('id');
        $c = 0;
        foreach (self::ORNAMENTS as $categoryName => [$emoji, $code, $noun, $sizes, $colors, $cost, $price]) {
            $category = $this->category($shop, $categoryName, $emoji);
            foreach (self::STYLES as $i => $style) {
                $article = $code.'-'.(101 + $i);
                // a spread of prices between designs, rounded to whole tens of taka
                $p = (int) (round($price * (1 + ($i % 7) * 0.12) / 10) * 10);
                $k = (int) (round($cost * (1 + ($i % 7) * 0.12) / 10) * 10);
                $product = Product::create([
                    'name' => $this->styled($style, $noun).' '.$article, 'name_en' => $this->styled($style, $noun).' '.$article, 'category_id' => $category->id,
                    'unit_id' => $unit, 'emoji' => $emoji, 'barcode' => 'OR-'.$article, 'cost' => $k, 'price' => $p, 'stock' => 0,
                ]);
                $total = 0;
                foreach ($colors as $color) {
                    foreach ($sizes as $size) {
                        $qty = 12 + (($c++ * 7) % 49); // 12..60, the same on every machine
                        ProductVariant::create([
                            'product_id' => $product->id, 'size' => $size, 'color' => $color,
                            'barcode' => 'OR-'.$article.'-'.self::COLOR_CODES[$color].'-'.$size,
                            'price' => $p, 'cost' => $k, 'stock' => $qty,
                        ]);
                        $total += $qty;
                    }
                }
                Product::withoutGlobalScopes()->whereKey($product->id)->update(['stock' => $total]);
                IntakeLedger::record($product, null, (float) $total, (float) $k, 'product_create');
            }
        }
    }

    private function seedJewellery(Shop $shop): void
    {
        $rows = [];
        foreach (self::RATES as $metal => $grades) {
            foreach ($grades as $grade => $rate) {
                $rows[] = ['metal' => $metal, 'grade' => (string) $grade, 'rate' => $rate];
            }
        }
        Jewellery::saveRates($rows);

        $unit = Unit::where('name', 'like', '%পিস%')->value('id');
        $grades = ['22', '22', '22', '21', '22', '21', '22', '18', '22', 'sonaton'];
        $n = 0;
        foreach (self::LINES as $categoryName => [$emoji, $metal, $min, $max, $fewest, $most]) {
            $category = $this->category($shop, $categoryName, $emoji);
            $noun = str_replace('রুপার ', '', $categoryName);
            for ($i = 0; $i < self::PIECES_PER_LINE; $i++) {
                $n++;
                // weights climb from the lightest to the heaviest of the line, with a rati or two on top so they look weighed
                $anna = $min + ($max - $min) * $i / (self::PIECES_PER_LINE - 1);
                $points = (int) (round($anna * 60 / 10) * 10) + ($n % 3) * 10;
                $vori = $points / 960;
                $making = (int) (round(($metal === 'gold' ? 300 + $vori * 9000 : 80 + $vori * 350) / 10) * 10);
                $stone = $i % 3 === 0 && in_array($categoryName, ['নেকলেস', 'ব্রাইডাল সেট', 'পেনডেন্ট সেট', 'আংটি', 'টিকলি'], true) ? 800 + $i * 120 : 0;

                Jewellery::add([
                    'title' => ($metal === 'silver' ? 'রুপার ' : '').$this->styled(self::STYLES[($i + $n) % count(self::STYLES)], $noun),
                    'metal' => $metal, 'grade' => $grades[$n % count($grades)], 'weight_points' => $points,
                    'making_charge' => $making, 'stone_charge' => $stone, 'emoji' => $emoji,
                    'category_id' => $category->id, 'unit_id' => $unit, 'qty' => $fewest + ($n % ($most - $fewest + 1)),
                ]);
            }
        }
    }

    // ------------------------------------------------------------------ a few days of history, through the real code

    private function at(Carbon $when): void
    {
        Carbon::setTestNow($when);
        Tenancy::forgetShopCache();
        Tenancy::set($this->shopId);
        Auth::guard('web')->setUser($this->owner);
    }

    private function req(array $payload): Request
    {
        $r = Request::create('/demo', 'POST', $payload);
        $r->setUserResolver(fn () => $this->owner);
        $r->headers->set('Accept', 'application/json');
        app()->instance('request', $r);

        return $r;
    }

    private function oops(string $what, \Throwable $e): void
    {
        $this->problems[] = $what.': '.Str::limit($e instanceof \Illuminate\Validation\ValidationException ? implode(' | ', collect($e->errors())->flatten()->all()) : $e->getMessage(), 180);
    }

    /** @param  int[]  $picks  which designs (by position among the shop's products) go on the bill */
    private function sell(Carbon $when, array $picks, ?array $customer = null, int $duePercent = 0, string $method = 'cash', array $extra = []): ?Sale
    {
        $this->at($when);
        $ids = Product::orderBy('id')->pluck('id');
        $items = [];
        $total = 0.0;
        foreach ($picks as $pick) {
            $product = Product::find($ids[$pick % $ids->count()]);
            $variant = ProductVariant::where('product_id', $product->id)->where('stock', '>', 0)->orderBy('id')->first();
            $items[] = ['product_id' => $product->id, 'product_variant_id' => $variant?->id, 'qty' => 1];
            $total += (float) ($variant?->price ?? $product->price);
        }
        // the part left on the customer's name, to the hundred
        $due = round($total * $duePercent / 100 / 100) * 100;
        $paid = round($total - $due, 2);
        $data = ['items' => $items, 'payments' => $paid > 0 ? [['method' => $method, 'amount' => $paid]] : [], 'client_uuid' => (string) Str::uuid()] + $extra;
        if ($customer) {
            [$data['customer_phone'], $data['customer_name']] = $customer;
        }
        try {
            return PosController::performCheckout($data, $this->shopId, $this->owner->id);
        } catch (\Throwable $e) {
            $this->oops('sale '.$when->toDateString(), $e);

            return null;
        }
    }

    private function seedHistory(string $kind): void
    {
        $today = Carbon::today();
        $day = fn (int $ago, int $h, int $m = 0) => $today->copy()->subDays($ago)->setTime($h, $m);
        $nasrin = ['01700000061', 'Nasrin Akter'];
        $salma = ['01800000062', 'Salma Begum'];
        $rupa = ['01900000063', 'Rupa Sultana'];
        // ornaments go several small things to a bill, a jeweller one piece per bill
        $b = $kind === 'ornaments' ? fn (int $s) => [$s, $s + 17, $s + 61] : fn (int $s) => [$s];

        $this->sell($day(6, 11, 15), $b(3));
        $this->sell($day(5, 12, 40), $b(25), method: 'bkash');
        $this->sell($day(4, 17, 5), $b(48), $nasrin, duePercent: 40);
        $this->sell($day(3, 13, 30), $b(92));
        $this->sell($day(3, 18, 20), $b(130));
        $this->sell($day(2, 11, 50), $b(9), $salma, duePercent: 25);
        $this->sell($day(2, 16, 10), $b(150), method: 'nagad');
        $this->sell($day(1, 12, 0), $b(71));
        $this->sell($day(1, 19, 25), $b(110), method: 'bkash');
        $this->sell($day(0, 0, 10), $b(56));
        $this->sell($day(0, 0, 25), $b(14));

        // two orders taken on an advance: one still waiting, one collected and handed over
        $this->sell($day(2, 14, 0), $b(33), $rupa, duePercent: 70, extra: ['booking' => true, 'booking_date' => $today->copy()->addDays(5)->toDateString()]);
        $handed = $this->sell($day(4, 10, 20), $b(85), $salma, duePercent: 60, extra: ['booking' => true, 'booking_date' => $today->copy()->subDay()->toDateString()]);
        if ($handed && ($booking = Booking::where('sale_id', $handed->id)->first())) {
            $this->at($day(1, 15, 0));
            try {
                app(BookingController::class)->collect($this->req(['amount' => $booking->balance(), 'method' => 'cash']), $booking);
            } catch (\Throwable $e) {
                $this->oops('collect booking', $e);
            }
        }

        // part of an old credit sale comes back in
        $this->at($day(1, 16, 30));
        try {
            $c = Customer::where('phone', $nasrin[0])->firstOrFail();
            app(PaymentController::class)->store($this->req(['amount' => min(500, (float) $c->due), 'method' => 'cash', 'client_uuid' => (string) Str::uuid()]), $c);
        } catch (\Throwable $e) {
            $this->oops('collect due', $e);
        }
        Carbon::setTestNow();
    }
}
