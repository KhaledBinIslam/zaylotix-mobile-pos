<?php

namespace App\Console\Commands;

use App\Http\Controllers\App\BookingController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\PosController;
use App\Http\Controllers\App\ReturnController;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Support\ArticleSerial;
use App\Support\DemoArticleCatalog;
use App\Support\Tenancy;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Roxie, round 2 (2026-12-09). The prospect sent a photo of the paper "DAILY SALES & STOCK SHEET" he runs the shop on today
 * and asked for: every product on that sheet in the app (Chunky shoes, Fita shoe, Factory / Chaina slipper, Crocs, Sneakers,
 * Belt, Wallet long/short, Chelsea, Half shoes, Shoe shiner / colour / brush, Key ring, Socks) with stock AND sales, advance
 * booking, due / return / exchange, a hold that is easy to reach and a phone menu that slides in from the side.
 *
 * This command is the DATA half of that, layered on top of shop:setup-roxie (which must have run first — it finds the shop by the
 * owner's phone, exactly like that command):
 *  - grants the new switches (advance_booking, quick_hold, mobile_drawer) — added, never removed;
 *  - adds the sheet's lines as categories: the shoe lines get colour x size stock (the same article flow as the rest of the shop),
 *    the small things (belt, polish, brush, key ring, socks) are plain products with a stock count;
 *  - writes a week of believable history THROUGH THE REAL CODE (PosController::performCheckout, ReturnController::process,
 *    PaymentController::store, BookingController::collect — never raw inserts): cash and bKash sales, two credit sales, a due
 *    collection, a refund, an exchange, and three advance bookings (one waiting, one overdue, one collected and handed over).
 * Names, prices and customers are SAMPLE data. Sales are written only while the shop has none, so a re-run never doubles them.
 */
class SetupRoxieSheet extends Command
{
    protected $signature = 'shop:setup-roxie-sheet {--dry-run} {--no-sales} {--qty=6}';

    protected $description = 'Roxie round 2: the stock-sheet products with stock, new feature switches, and a week of demo sales / due / return / exchange / bookings (needs shop:setup-roxie first).';

    private const OWNER_PHONE = '01855425651';

    private const SIZES = ['39', '40', '41', '42', '43', '44'];

    private const NEW_FEATURES = ['advance_booking', 'quick_hold', 'mobile_drawer', 'returns'];

    /** the shoe lines on the sheet: category => [emoji, article code, serial start, sizes, colours, cost, price] — top-level categories, like the sheet's own lines */
    private const SHOE_LINES = [
        'Chunky Shoes' => ['👟', 'CK', 10001, self::SIZES, ['Black', 'Chocolate', 'White'], 1100, 1950],
        'Fita Shoe' => ['👞', 'FT', 10001, self::SIZES, ['Black', 'Chocolate'], 900, 1650],
        'Factory Slipper' => ['🩴', 'FS', 10001, self::SIZES, ['Black', 'Chocolate'], 220, 420],
        'Chaina Slipper' => ['🩴', 'CN', 10001, self::SIZES, ['Black', 'Chocolate', 'White'], 180, 350],
        'Crocs' => ['🩴', 'CR', 10001, self::SIZES, ['Black', 'Chocolate', 'White'], 420, 790],
        'Sneakers' => ['👟', 'SK', 10001, self::SIZES, ['Black', 'White'], 1050, 1950],
        'Half Shoes' => ['🥿', 'HS', 10001, self::SIZES, ['Black', 'Chocolate'], 950, 1750],
        'Wallet' => ['👛', 'WL', 10001, ['Long', 'Short'], ['Black', 'Chocolate'], 250, 550], // the sheet's "Wallet - Long / Short"
    ];

    /** the small things: category => [emoji, [[name, cost, price, unit]]] — plain products, one stock figure each */
    private const PLAIN_LINES = [
        'Belt' => ['🪢', [['Leather Belt', 280, 550, 'পিস'], ['Casual Belt', 180, 380, 'পিস']]],
        'Shoe Shiner' => ['✨', [['Shoe Shiner Sponge', 35, 90, 'পিস'], ['Shoe Shiner Liquid', 90, 180, 'পিস']]],
        'Shoe Colour' => ['🎨', [['Shoe Colour Black', 60, 120, 'পিস'], ['Shoe Colour Brown', 60, 120, 'পিস'], ['Shoe Colour Neutral', 60, 120, 'পিস']]],
        'Shoe Brush' => ['🧹', [['Shoe Brush Small', 40, 100, 'পিস'], ['Shoe Brush Big', 70, 150, 'পিস']]],
        'Key Ring' => ['🔑', [['Key Ring Leather', 45, 120, 'পিস'], ['Key Ring Metal', 30, 80, 'পিস']]],
        'Socks (মোজা)' => ['🧦', [['Socks Black (মোজা)', 35, 80, 'জোড়া'], ['Socks White (মোজা)', 35, 80, 'জোড়া'], ['Socks Ankle (মোজা)', 30, 70, 'জোড়া']]],
    ];

    private User $owner;

    private int $shopId;

    /** @var array<string,int> */
    private array $stats = ['sales' => 0, 'credit' => 0, 'collections' => 0, 'returns' => 0, 'exchanges' => 0, 'bookings' => 0, 'delivered' => 0];

    /** @var array<int,string> */
    private array $problems = [];

    public function handle(): int
    {
        $shop = Shop::withoutGlobalScopes()->where('phone', self::OWNER_PHONE)->first();
        if (! $shop) {
            $this->error('Roxie শপ পাওয়া যায়নি — আগে php artisan shop:setup-roxie চালান।');

            return self::FAILURE;
        }
        $qty = max(0, (float) $this->option('qty'));
        $shoeArticles = 2;
        $plainCount = array_sum(array_map(fn ($l) => count($l[1]), self::PLAIN_LINES));
        $variantCount = 0;
        foreach (self::SHOE_LINES as [, , , $sizes, $colors]) {
            $variantCount += count($sizes) * count($colors) * $shoeArticles;
        }

        $this->info("--- Roxie round 2 (শপ ID {$shop->id}) ---");
        $this->line('নতুন সুইচ: '.implode(', ', self::NEW_FEATURES));
        $this->line('শিটের জুতা/ওয়ালেট লাইন: '.implode(', ', array_keys(self::SHOE_LINES)).' — '.(count(self::SHOE_LINES) * $shoeArticles)." আর্টিকেল, {$variantCount} ভ্যারিয়েন্ট, প্রতিটায় স্টক {$qty}");
        $this->line('ছোট আইটেম: '.implode(', ', array_keys(self::PLAIN_LINES))." — {$plainCount}টা পণ্য");
        $hasSales = Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->exists();
        $this->line($this->option('no-sales') ? 'ডেমো বিক্রি: বাদ (--no-sales)' : ($hasSales ? 'ডেমো বিক্রি: আগেই বিক্রি আছে, তাই নতুন লেখা হবে না' : 'ডেমো বিক্রি: একসপ্তাহের বিক্রি, বাকি, ফেরত, এক্সচেঞ্জ ও ৩টা বুকিং লেখা হবে'));

        if ($this->option('dry-run')) {
            $this->info('এটা শুধু প্রিভিউ — কিছু লেখা হয়নি।');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($shop, $qty, $shoeArticles) {
            (new FeatureSeeder)->run();
            $shop->features()->syncWithoutDetaching(Feature::whereIn('key', self::NEW_FEATURES)->pluck('id'));
            $this->seedShoeLines($shop, $shoeArticles, $qty);
            $this->seedPlainLines($shop);
        });

        if (! $this->option('no-sales') && ! $hasSales) {
            $this->shopId = $shop->id;
            $this->owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
            try {
                $this->seedHistory();
            } finally {
                Carbon::setTestNow();
            }
        }

        $this->newLine();
        $this->info('✅ Roxie round 2 সম্পন্ন।');
        $this->line('পণ্য: '.Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count().' · ভ্যারিয়েন্ট: '.ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->line('বিক্রি: '.json_encode($this->stats));
        foreach ($this->problems as $p) {
            $this->warn('⚠ '.$p);
        }

        return $this->problems ? self::FAILURE : self::SUCCESS;
    }

    private function seedShoeLines(Shop $shop, int $articles, float $qty): void
    {
        DemoArticleCatalog::seedInto($shop, self::SHOE_LINES, 'ROX', $articles, $qty);

        $pair = Unit::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'জোড়া')->value('id');
        foreach (self::SHOE_LINES as $name => [, $code, $band]) {
            $category = ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', $name)->first();
            $category?->update(['name_en' => $name]);
            if ($pair && $name !== 'Wallet') {
                Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('category_id', $category?->id)->update(['unit_id' => $pair]);
            }
            // the next article typed in this line lands after the sample ones, never on one of them
            ArticleSerial::bumpFloor($shop, $code, $band + $articles, $band);
        }
    }

    private function seedPlainLines(Shop $shop): void
    {
        $units = Unit::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('id', 'name');
        $piece = $units->first(fn ($id, $name) => str_contains($name, 'পিস'));
        $n = 0;
        foreach (self::PLAIN_LINES as $categoryName => [$emoji, $items]) {
            $category = ProductCategory::withoutGlobalScopes()->updateOrCreate(
                ['shop_id' => $shop->id, 'name' => $categoryName],
                ['name_en' => $categoryName, 'emoji' => $emoji, 'parent_id' => null]
            );
            foreach ($items as [$name, $cost, $price, $unitName]) {
                $n++;
                Product::withoutGlobalScopes()->updateOrCreate(
                    ['shop_id' => $shop->id, 'name' => $name],
                    [
                        'category_id' => $category->id, 'unit_id' => $units[$unitName] ?? $piece, 'emoji' => $emoji,
                        'barcode' => 'ROX-ACC-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
                        'cost' => $cost, 'price' => $price, 'stock' => 24, 'deleted_at' => null,
                    ]
                );
            }
        }
    }

    // ------------------------------------------------------------------ the week of history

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

    /** the sample article of a category (lowest id) and, for a variant line, the colour x size row — [product id, variant id, unit price] */
    private function find(string $category, ?string $color = null, ?string $size = null, ?string $name = null): array
    {
        $cat = ProductCategory::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('name', $category)->firstOrFail();
        $q = Product::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('category_id', $cat->id)->whereNull('deleted_at')->orderBy('id');
        $product = ($name ? $q->where('name', $name) : $q)->firstOrFail();
        if ($color === null) {
            return [$product->id, null, (float) $product->price];
        }
        $v = ProductVariant::withoutGlobalScopes()->where('product_id', $product->id)->where('color', $color)->where('size', $size)->firstOrFail();

        return [$product->id, $v->id, (float) ($v->price ?? $product->price)];
    }

    /**
     * One real checkout. $lines = [[category, colour|null, size|null, qty, ?article name]], $due = what stays on the customer's name,
     * $method = how the paid part came in, $extra = checkout fields such as booking / booking_date.
     */
    private function sell(Carbon $when, array $lines, ?array $customer = null, float $due = 0, string $method = 'cash', array $extra = []): ?Sale
    {
        $this->at($when);
        $items = [];
        $total = 0.0;
        foreach ($lines as $l) {
            [$pid, $vid, $price] = $this->find($l[0], $l[1] ?? null, $l[2] ?? null, $l[4] ?? null);
            $items[] = ['product_id' => $pid, 'product_variant_id' => $vid, 'qty' => $l[3]];
            $total += $price * $l[3];
        }
        $paid = round($total - $due, 2);
        $data = ['items' => $items, 'payments' => $paid > 0 ? [['method' => $method, 'amount' => $paid]] : [], 'client_uuid' => (string) Str::uuid()] + $extra;
        if ($customer) {
            $data['customer_phone'] = $customer[0];
            $data['customer_name'] = $customer[1];
        }
        try {
            $sale = PosController::performCheckout($data, $this->shopId, $this->owner->id);
        } catch (\Throwable $e) {
            $this->oops('sale '.$when->toDateString(), $e);

            return null;
        }
        $this->stats['sales']++;
        if ($due > 0) {
            $this->stats['credit']++;
        }

        return $sale;
    }

    private function seedHistory(): void
    {
        $today = Carbon::today();
        $day = fn (int $ago, int $h, int $m = 0) => $today->copy()->subDays($ago)->setTime($h, $m);

        $rahim = ['01700000011', 'Rahim Uddin'];
        $karim = ['01800000022', 'Karim Hossain'];
        $shapla = ['01900000033', 'Shapla Akter'];
        $jahid = ['01600000044', 'Jahid Hasan'];

        $this->sell($day(5, 11, 20), [['Sneakers', 'Black', '42', 1], ['Shoe Shiner', null, null, 1, 'Shoe Shiner Sponge']]);
        $this->sell($day(5, 15, 40), [['Chaina Slipper', 'Black', '41', 2]]);
        $this->sell($day(4, 12, 5), [['Chunky Shoes', 'Chocolate', '43', 1], ['Socks (মোজা)', null, null, 2, 'Socks Black (মোজা)']], $rahim, due: 700);
        $this->sell($day(4, 18, 30), [['Crocs', 'White', '40', 1]], method: 'bkash');
        $this->sell($day(3, 11, 10), [['Fita Shoe', 'Black', '42', 1], ['Belt', null, null, 1, 'Leather Belt']]);
        $this->sell($day(3, 16, 45), [['Wallet', 'Black', 'Long', 2]]);
        $this->sell($day(3, 19, 0), [['Half Shoes', 'Chocolate', '41', 1]], $karim, due: 1000);
        $this->sell($day(2, 13, 15), [['Factory Slipper', 'Black', '42', 3]]);
        $chelsea = $this->sell($day(2, 17, 50), [['Leather Chelsea', 'Black', '43', 1]]);
        $formal = $this->sell($day(1, 12, 30), [['Formal Shoes', 'Black', '42', 1], ['Shoe Colour', null, null, 1, 'Shoe Colour Black'], ['Shoe Brush', null, null, 1, 'Shoe Brush Small']]);
        $this->sell($day(1, 18, 10), [['Key Ring', null, null, 2, 'Key Ring Leather'], ['Socks (মোজা)', null, null, 1, 'Socks White (মোজা)']]);
        $this->sell($day(0, 11, 0), [['Sneakers', 'White', '41', 1]], method: 'bkash');

        // advance bookings: the advance is the payment, the rest stays on the customer's name
        $waiting = $this->sell($day(3, 14, 0), [['Leather Chelsea', 'Chocolate', '42', 1]], $shapla, due: 1800, extra: ['booking' => true, 'booking_date' => $today->copy()->addDays(2)->toDateString()]);
        $handed = $this->sell($day(4, 10, 30), [['Suede Chelsea', 'Black', '41', 1]], $jahid, due: 1700, extra: ['booking' => true, 'booking_date' => $today->copy()->subDays(1)->toDateString()]);
        $late = $this->sell($day(2, 20, 0), [['Sneakers', 'White', '43', 1]], $rahim, due: 1450, extra: ['booking' => true, 'booking_date' => $today->copy()->subDays(1)->toDateString()]);
        foreach ([$waiting, $handed, $late] as $s) {
            $s && $this->stats['bookings']++;
        }

        // the customer comes for the booked pair: the balance is collected and it is handed over (the Bookings page's own action)
        if ($handed && ($booking = Booking::where('sale_id', $handed->id)->first())) {
            $this->at($day(1, 15, 20));
            try {
                app(BookingController::class)->collect($this->req(['amount' => 1700, 'method' => 'cash']), $booking);
                $this->stats['delivered']++;
            } catch (\Throwable $e) {
                $this->oops('collect booking', $e);
            }
        }

        // a part-payment on an old credit sale (the normal due collection)
        $this->at($day(2, 14, 0));
        try {
            $c = Customer::where('phone', $rahim[0])->first();
            app(PaymentController::class)->store($this->req(['amount' => 400, 'method' => 'cash', 'client_uuid' => (string) Str::uuid()]), $c);
            $this->stats['collections']++;
        } catch (\Throwable $e) {
            $this->oops('collect due', $e);
        }

        // an exchange (wrong size: 43 -> 44, same article and price) and a refund (customer changed their mind)
        if ($chelsea && ($item = SaleItem::where('sale_id', $chelsea->id)->first())) {
            $this->at($day(1, 13, 0));
            [$pid, $vid] = $this->find('Leather Chelsea', 'Black', '44');
            try {
                app(ReturnController::class)->process($this->req([
                    'sale_id' => $chelsea->id, 'action' => 'exchange', 'reason' => 'সাইজ হয়নি',
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                    'new_items' => [['product_id' => $pid, 'product_variant_id' => $vid, 'qty' => 1]],
                ]));
                $this->stats['exchanges']++;
            } catch (\Throwable $e) {
                $this->oops('exchange', $e);
            }
        }
        if ($formal && ($item = SaleItem::where('sale_id', $formal->id)->whereNotNull('product_variant_id')->first())) {
            $this->at($day(0, 10, 15));
            try {
                app(ReturnController::class)->process($this->req([
                    'sale_id' => $formal->id, 'action' => 'refund', 'reason' => 'পছন্দ হয়নি',
                    'lines' => [['sale_item_id' => $item->id, 'qty' => 1, 'condition' => 'resalable']],
                ]));
                $this->stats['returns']++;
            } catch (\Throwable $e) {
                $this->oops('refund', $e);
            }
        }
    }
}
