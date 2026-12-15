<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** shop:setup-shoe-outlet — New Balance: New Valance's screens for ONE shop (no head office, no counters), with the light yellow theme. */
class SetupShoeOutletShopTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '01900777002';

    private function setUpShop(): array
    {
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => self::PHONE, '--password' => 'secret1234'])->assertSuccessful();
        $shop = Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();

        return [$shop, User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail()];
    }

    private function asOwner(User $owner): static
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($owner, 'web');
    }

    public function test_it_opens_one_outlet_with_no_head_office_no_counters_and_no_demo_data(): void
    {
        [$shop] = $this->setUpShop();

        $this->assertSame('New Balance', $shop->name);
        $this->assertNull($shop->parent_shop_id);
        $this->assertFalse((bool) $shop->is_head_office);
        $this->assertSame(1, Shop::withoutGlobalScopes()->count());
        $keys = $shop->featureKeys()->all();
        foreach (['shoe_quick', 'shoe_theme_yellow', 'shoe_daily_khata', 'barcode_printing', 'returns', 'reports'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertNotContains('shared_catalog', $keys);
        $this->assertNotContains('shared_stock_pool', $keys);
        $this->assertSame(['Accessories', 'Baby', 'Gents', 'Ladies'], ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('name')->pluck('name')->all());
        $this->assertSame(0, Product::withoutGlobalScopes()->count());
    }

    public function test_the_owner_adds_an_article_sells_it_and_the_exports_carry_no_counter_section(): void
    {
        [$shop, $owner] = $this->setUpShop();

        $this->asOwner($owner)->get('/app/home')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Shoe/Dashboard')->where('isHeadOffice', false)->where('isCounter', false));

        $this->asOwner($owner)->postJson('/app/shoe/products', [
            'name' => 'NB 574', 'price' => 3500, 'cost' => 2000,
            'cells' => [['color' => 'Black', 'size' => '41', 'qty' => 5]],
        ])->assertOk();
        $cell = ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail();
        $this->asOwner($owner)->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $cell->product_id, 'product_variant_id' => $cell->id, 'qty' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 7000]],
        ])->assertOk();
        $this->assertSame(3, (int) $cell->fresh()->stock);
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());

        $this->asOwner($owner)->get('/app/daily-khata?range=today')->assertOk()->assertInertia(fn ($page) => $page->component('App/DailyKhata/Index'));

        $csv = $this->asOwner($owner)->get('/app/shoe/sales/export/csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('NB 574', $csv);
        $this->assertStringNotContainsString('কাউন্টার', $csv);
        foreach (['/app/shoe/sales/export/pdf', '/app/shoe/stock/export/pdf'] as $url) {
            $this->assertStringStartsWith('%PDF', $this->asOwner($owner)->get($url)->assertOk()->getContent());
        }
    }

    public function test_dry_run_writes_nothing_and_a_rerun_changes_nothing(): void
    {
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => self::PHONE, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Shop::withoutGlobalScopes()->count());

        [$shop, $owner] = $this->setUpShop();
        $hash = $owner->password;
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => self::PHONE])->assertSuccessful();
        $this->assertSame(1, Shop::withoutGlobalScopes()->count());
        $this->assertSame($hash, $owner->fresh()->password);
        $this->assertSame(4, ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_it_refuses_another_shops_phone_and_a_missing_phone(): void
    {
        $this->artisan('shop:setup-newvalance', ['--password' => 'x'])->assertSuccessful();
        $before = Shop::withoutGlobalScopes()->count();

        // the New Valance phone, under another name and under its own name (it has counters)
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => '01900777001'])->assertFailed();
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Valance', '--phone' => '01900777001'])->assertFailed();
        $this->artisan('shop:setup-shoe-outlet', ['name' => 'New Balance'])->assertFailed();

        $this->assertSame($before, Shop::withoutGlobalScopes()->count());
        $main = Shop::withoutGlobalScopes()->where('phone', '01900777001')->firstOrFail();
        $this->assertNotContains('shoe_theme_yellow', $main->featureKeys()->all());
    }
}
