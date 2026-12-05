<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance isolation, the structural half: with the `shoe_quick` switch OFF a shop gets the old dashboard (component and props), none of the new routes
 * answer it, and nothing about the new work is wired in globally. The behavioural half is OtherShopScriptedDayTest (a day of trading, byte for byte), the
 * props/query fingerprint (tests/QA/isolation-props.php) and the screenshot comparison (tests/QA/browser/isolation-shots.js).
 */
class ShoeQuickIsolationTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private function asOwner(User $owner)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($owner, 'web');
    }

    /** the shoe routes, with any {parameter} filled by a number */
    private function shoeUris(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with((string) $r->getName(), 'app.shoe.')) {
                continue;
            }
            foreach (array_diff($r->methods(), ['HEAD']) as $m) {
                $out[] = [$m, '/'.preg_replace('/\{[^}]+\}/', '1', $r->uri()), $r->getName()];
            }
        }

        return $out;
    }

    public function test_a_shop_without_the_switch_gets_the_old_dashboard_with_the_old_props(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'reports');

        $this->asOwner($owner)->get('/app/home')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray();
            $this->assertSame('App/Home', $props['component']);
            // the shared Home page's own props, exactly the set it had before the New Valance work
            foreach (['todaySale', 'billsToday', 'weekSale', 'monthSale', 'totalDue', 'lowStockCount', 'outOfStockCount', 'productCount', 'recentSales', 'bestSellers', 'restaurant'] as $k) {
                $this->assertArrayHasKey($k, $props['props'], "Home keeps {$k}");
            }
            foreach (['shopName', 'branchName', 'isHeadOffice', 'branchList'] as $k) {
                $this->assertArrayNotHasKey($k, $props['props'], "no New Valance prop {$k} leaks into the old dashboard");
            }
            $this->assertNotContains('shoe_quick', $props['props']['features']);
        });
    }

    public function test_every_new_route_is_closed_to_a_shop_without_the_switch(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        foreach (['reports', 'accounts', 'barcode_printing', 'returns', 'purchases', 'product_variants', 'suppliers'] as $f) {
            $this->grantFeature($shop, $f);
        }
        $uris = $this->shoeUris();
        $this->assertNotEmpty($uris, 'the shoe routes are registered');

        foreach ($uris as [$method, $uri, $name]) {
            $res = $this->asOwner($owner)->call($method, $uri, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $this->assertSame(403, $res->getStatusCode(), "{$method} {$uri} ({$name}) must answer 403 for a shop without shoe_quick, got {$res->getStatusCode()}");
        }
    }

    public function test_the_switch_shop_gets_the_button_dashboard_and_no_retail_numbers(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'shoe_quick');

        $this->asOwner($owner)->get('/app/home')->assertOk()->assertInertia(function ($page) use ($shop) {
            $arr = $page->toArray();
            $this->assertSame('App/Shoe/Dashboard', $arr['component']);
            $this->assertSame($shop->name, $arr['props']['shopName']);
            foreach (['todaySale', 'billsToday', 'weekSale', 'monthSale', 'totalDue', 'recentSales', 'bestSellers', 'topDue', 'lowStockCount'] as $k) {
                $this->assertArrayNotHasKey($k, $arr['props'], "the button dashboard carries no {$k}");
            }
            $this->assertContains('shoe_quick', $arr['props']['features']);
        });
    }

    public function test_the_owner_of_a_head_office_lands_on_the_first_counter_once_and_can_still_pick_the_head_office(): void
    {
        [$main, $owner] = $this->createShopWithOwner(['is_head_office' => true]);
        $this->grantFeature($main, 'shoe_quick');
        $mk = fn (string $name) => Shop::create(['parent_shop_id' => $main->id, 'name' => $name, 'phone' => '019'.random_int(10000000, 99999999), 'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'trial', 'status' => 'active', 'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(), 'invoice_counter' => 1000, 'onboarded_at' => now()]);
        $b1 = $mk('Counter One');
        $b2 = $mk('Counter Two');
        // the setup command switches all three shops on; do the same here
        $this->grantFeature($b1, 'shoe_quick');
        $this->grantFeature($b2, 'shoe_quick');

        // first landing: sent to the first counter
        $this->asOwner($owner)->get('/app/home')->assertRedirect(route('app.home'));
        $this->assertSame($b1->id, session('active_branch_id'));

        $this->asOwner($owner)->withSession(['active_branch_id' => $b1->id])->get('/app/home')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Shoe/Dashboard')->where('isHeadOffice', false)->where('isCounter', true)->where('branchName', 'Counter One')->has('branchList', 3));

        // choosing the head office by hand sticks (no bounce) and shows the two counters to pick from
        $this->asOwner($owner)->withSession(['active_branch_id' => $main->id])->get('/app/home')->assertOk()->assertInertia(fn ($page) => $page
            ->where('isHeadOffice', true)->where('isCounter', false)->has('branchList', 3));
    }

    public function test_a_login_lands_on_the_button_dashboard_for_the_switch_shop_only(): void
    {
        // the login page quietly pre-loads POS, which leaves /app/pos as the intended URL — that must not skip this shop's dashboard
        [$shoe, $ownerShoe] = $this->createShopWithOwner(userAttrs: ['password' => 'secret1234']);
        $this->grantFeature($shoe, 'shoe_quick');
        $this->withSession(['url.intended' => url('/app/pos')])->post('/login', ['login' => $ownerShoe->phone, 'password' => 'secret1234'])
            ->assertRedirect(route('app.home'));
        auth('web')->logout();

        // a real deep link still wins
        $this->withSession(['url.intended' => url('/app/shoe/stock')])->post('/login', ['login' => $ownerShoe->phone, 'password' => 'secret1234'])
            ->assertRedirect(url('/app/shoe/stock'));
        auth('web')->logout();

        // every other shop keeps the sell-first landing, with or without the pre-loaded intended URL
        [, $plain] = $this->createShopWithOwner(userAttrs: ['password' => 'secret1234']);
        $this->withSession(['url.intended' => url('/app/pos')])->post('/login', ['login' => $plain->phone, 'password' => 'secret1234'])
            ->assertRedirect(url('/app/pos'));
        auth('web')->logout();
        $this->post('/login', ['login' => $plain->phone, 'password' => 'secret1234'])->assertRedirect(route('app.pos'));
    }

    public function test_nothing_of_the_new_work_is_wired_into_global_providers_or_observers(): void
    {
        // a global listener or observer would cost every shop; the New Valance work must live only behind the switch
        $provider = file_get_contents(base_path('app/Providers/AppServiceProvider.php'));
        $this->assertStringNotContainsString('Shoe', $provider);
        $this->assertStringNotContainsString('shoe_quick', $provider);
        foreach (glob(base_path('app/Models/*.php')) as $file) {
            $src = file_get_contents($file);
            if (str_contains($file, 'Shoe')) {
                continue;
            }
            $this->assertStringNotContainsString('ShoeVoidedStock', $src, basename($file));
            $this->assertStringNotContainsString('ShoeRestockLog', $src, basename($file));
        }
    }

    public function test_the_ordinary_shops_stock_pages_and_checkout_are_unaffected_by_a_second_shop_using_the_switch(): void
    {
        // two shops in one database: the New Valance counter sells, restocks and voids; the ordinary shop's rows must not change by a single value
        [$ordinary, $ownerOrd] = $this->createShopWithOwner(['cash_balance' => 5000]);
        $this->grantFeature($ordinary, 'reports');
        $p = Product::create(['shop_id' => $ordinary->id, 'name' => 'Plain', 'cost' => 10, 'price' => 20, 'stock' => 9]);
        $v = ProductVariant::create(['shop_id' => $ordinary->id, 'product_id' => $p->id, 'size' => '40', 'color' => 'Black', 'stock' => 9, 'barcode' => 'ZV5001']);
        $before = [
            'shop' => $ordinary->fresh()->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'cost', 'price']),
            'v' => $v->fresh()->only(['stock', 'cost', 'price']),
            'sales' => \App\Models\Sale::withoutGlobalScopes()->where('shop_id', $ordinary->id)->count(),
        ];

        $this->artisan('shop:setup-newvalance', ['--password' => 'x'])->assertSuccessful();
        $main = Shop::withoutGlobalScopes()->where('phone', '01900777001')->firstOrFail();
        $b1 = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->firstOrFail();
        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        $np = Product::create(['shop_id' => $main->id, 'name' => 'Valance Heel', 'cost' => 500, 'price' => 1000, 'stock' => 6]);
        ProductVariant::create(['shop_id' => $main->id, 'product_id' => $np->id, 'size' => '40', 'color' => 'Black', 'stock' => 6, 'barcode' => 'ZV8001']);
        $copy = ProductVariant::withoutGlobalScopes()->where('shop_id', $b1->id)->where('barcode', 'ZV8001')->firstOrFail();
        $this->asOwner($owner)->withSession(['active_branch_id' => $b1->id])->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $copy->product_id, 'product_variant_id' => $copy->id, 'qty' => 2, 'discount' => 100]],
            'payments' => [['method' => 'cash', 'amount' => 1900]],
        ])->assertOk();

        $after = [
            'shop' => $ordinary->fresh()->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'cost', 'price']),
            'v' => $v->fresh()->only(['stock', 'cost', 'price']),
            'sales' => \App\Models\Sale::withoutGlobalScopes()->where('shop_id', $ordinary->id)->count(),
        ];
        $this->assertEquals($before, $after, 'the ordinary shop changed because another shop traded');
    }
}
