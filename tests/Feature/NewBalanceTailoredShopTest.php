<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\User;
use App\Support\Reports;
use App\Support\Shoe\SalesSummary;
use App\Support\Shoe\ShoeProductService;
use App\Support\Tenancy;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** New Balance's list of 2026-12-16: every change sits behind its own switch, and a shoe shop without the switches is what it was. */
class NewBalanceTailoredShopTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private User $owner;

    private Product $product;

    private ProductVariant $variant;

    private function make(bool $tailored = true, string $counters = ''): void
    {
        $args = ['name' => 'New Balance', '--phone' => '01900777111', '--password' => 'test1234'];
        if ($tailored) {
            $args['--tailored'] = true;
        }
        if ($counters !== '') {
            $args['--counters'] = $counters;
        }
        $this->assertSame(0, Artisan::call('shop:setup-shoe-outlet', $args), Artisan::output());
        $this->shop = Shop::withoutGlobalScopes()->where('phone', '01900777111')->firstOrFail();
        $this->owner = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('role', 'owner')->firstOrFail();
        Tenancy::set($this->shop->id);
        $this->product = Product::create(['name' => 'G-501', 'price' => 6000, 'cost' => 4000, 'stock' => 20]);
        $this->variant = ProductVariant::create(['product_id' => $this->product->id, 'size' => '42', 'color' => 'Black', 'stock' => 20]);
    }

    private function sell(array $payments, array $line = [], ?User $as = null)
    {
        Tenancy::clear();

        return $this->actingAs($as ?? $this->owner)->postJson(route('app.pos.checkout'), [
            'items' => [array_merge(['product_id' => $this->product->id, 'product_variant_id' => $this->variant->id, 'qty' => 1], $line)],
            'payments' => $payments,
        ]);
    }

    private function lastSale(): Sale
    {
        return Sale::withoutGlobalScopes()->where('shop_id', $this->shop->id)->latest('id')->firstOrFail();
    }

    public function test_bank_and_card_pay_a_bill_and_land_in_the_bank_balance(): void
    {
        $this->make();

        $this->sell([['method' => 'bank', 'amount' => 6000]])->assertOk();
        $this->assertSame('bank', $this->lastSale()->payment_mode);
        $this->sell([['method' => 'card', 'amount' => 6000]])->assertOk();
        $this->assertSame('card', $this->lastSale()->payment_mode);
        $this->sell([['method' => 'card', 'amount' => 2500], ['method' => 'cash', 'amount' => 3500]])->assertOk();

        $shop = $this->shop->fresh();
        $this->assertEquals(14500, (float) $shop->bank_balance);
        $this->assertEquals(3500, (float) $shop->cash_balance);
        $this->assertSame(2, SalePayment::withoutGlobalScopes()->where('shop_id', $shop->id)->where('method', 'card')->count());
    }

    public function test_a_shop_without_the_switch_cannot_be_paid_by_bank_or_card(): void
    {
        $this->make(false);

        $this->sell([['method' => 'bank', 'amount' => 6000]])->assertStatus(422);
        $this->sell([['method' => 'card', 'amount' => 6000]])->assertStatus(422);
    }

    public function test_a_voided_card_bill_takes_the_money_back_out_of_the_bank_balance(): void
    {
        $this->make();
        $this->sell([['method' => 'card', 'amount' => 6000]])->assertOk();
        $sale = $this->lastSale();

        Tenancy::clear();
        $response = $this->actingAs($this->owner)->delete(route('app.sales.destroy', $sale->id), ['reason' => 'test bill']);
        $this->assertLessThan(400, $response->getStatusCode());

        $this->assertNotNull($sale->fresh()->voided_at);
        $this->assertEquals(0, (float) $this->shop->fresh()->bank_balance);
        $this->assertEquals(0, (float) $this->shop->fresh()->cash_balance);
    }

    public function test_a_pair_can_be_sold_above_its_price(): void
    {
        $this->make();

        $this->sell([['method' => 'cash', 'amount' => 6500]], ['sell_price' => 6500])->assertOk();

        $sale = $this->lastSale();
        $this->assertEquals(6500, (float) $sale->total);
        $this->assertEquals(2500, (float) $sale->profit);
        $this->assertEquals(6500, (float) $sale->items()->withoutGlobalScopes()->first()->price);
    }

    public function test_sell_price_can_only_raise_the_price(): void
    {
        $this->make();

        $this->sell([['method' => 'cash', 'amount' => 6000]], ['sell_price' => 100])->assertOk();

        $this->assertEquals(6000, (float) $this->lastSale()->total);
    }

    public function test_sell_price_is_ignored_without_the_switch(): void
    {
        $this->make(false);

        $this->sell([['method' => 'cash', 'amount' => 6000]], ['sell_price' => 9000])->assertOk();

        $this->assertEquals(6000, (float) $this->lastSale()->total);
    }

    public function test_a_pair_can_be_sold_at_a_loss(): void
    {
        $this->make();

        $this->sell([['method' => 'cash', 'amount' => 3000]], ['discount' => 3000])->assertOk();

        $this->assertEquals(3000, (float) $this->lastSale()->total);
        $this->assertEquals(-1000, (float) $this->lastSale()->profit);
    }

    public function test_daily_khata_net_profit_is_the_sales_profit_and_expense_stays_apart(): void
    {
        $this->make();
        $this->sell([['method' => 'cash', 'amount' => 6000]])->assertOk();
        Tenancy::set($this->shop->id);
        \App\Models\Expense::create(['category' => 'daily', 'amount' => 5000, 'date' => now()->toDateString()]);
        Tenancy::clear();

        $this->actingAs($this->owner)->get(route('app.dailyKhata', ['range' => 'today']))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('khata.totals.net', fn ($v) => (float) $v === 2000.0)
                ->where('khata.rows.0.net', fn ($v) => (float) $v === 2000.0)
                ->where('khata.totals.expense', fn ($v) => (float) $v === 5000.0));

        // the shared report underneath is untouched
        $this->assertEquals(-3000, Reports::dailyKhata([$this->shop->id], now()->toDateString(), now()->toDateString())['totals']['net']);
    }

    public function test_daily_khata_without_the_switch_still_takes_expense_off(): void
    {
        $this->make(false);
        $this->sell([['method' => 'cash', 'amount' => 6000]])->assertOk();
        Tenancy::set($this->shop->id);
        \App\Models\Expense::create(['category' => 'daily', 'amount' => 5000, 'date' => now()->toDateString()]);
        Tenancy::clear();

        $this->actingAs($this->owner)->get(route('app.dailyKhata', ['range' => 'today']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('khata.totals.net', fn ($v) => (float) $v === -3000.0));
    }

    public function test_the_two_counter_logins_are_made_once_and_can_sell(): void
    {
        $this->make(true, 'Counter 1,Counter 2');
        $staff = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('role', 'staff')->orderBy('name')->get();
        $this->assertSame(['Counter 1', 'Counter 2'], $staff->pluck('name')->all());
        $this->assertSame(2, $staff->pluck('phone')->unique()->count());
        preg_match_all('/পাসওয়ার্ড (\d{6})/u', Artisan::output(), $m);
        $hashes = $staff->pluck('password')->all();

        $this->sell([['method' => 'cash', 'amount' => 6000]], [], $staff[0])->assertOk();

        Artisan::call('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => '01900777111', '--tailored' => true, '--counters' => 'Counter 1,Counter 2']);
        $again = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('role', 'staff')->orderBy('name')->get();
        $this->assertSame($hashes, $again->pluck('password')->all());
    }

    public function test_a_counter_password_from_the_console_really_logs_in(): void
    {
        $this->make();
        Artisan::call('shop:setup-shoe-outlet', ['name' => 'New Balance', '--phone' => '01900777111', '--counters' => 'Counter 1']);
        preg_match('/পাসওয়ার্ড (\d{6})/u', Artisan::output(), $m);
        $staff = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('name', 'Counter 1')->firstOrFail();

        $this->assertTrue(Hash::check($m[1] ?? 'no-password-printed', $staff->password));
    }

    public function test_sales_are_split_by_counter_and_add_up_to_the_headline(): void
    {
        $this->make(true, 'Counter 1,Counter 2');
        [$one, $two] = User::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('role', 'staff')->orderBy('name')->get()->all();
        $this->sell([['method' => 'cash', 'amount' => 6000]], [], $one)->assertOk();
        $this->sell([['method' => 'card', 'amount' => 6500]], ['sell_price' => 6500], $two)->assertOk();
        $this->sell([['method' => 'nagad', 'amount' => 5000]], ['discount' => 1000], $two)->assertOk();

        $today = now()->toDateString();
        $d = SalesSummary::build([$this->shop->id], $today, $today, true, true);
        $by = collect($d['staff'])->keyBy('name');

        $this->assertSame(1, $by['Counter 1']['bills']);
        $this->assertEquals(6000, $by['Counter 1']['net']);
        $this->assertSame(2, $by['Counter 2']['bills']);
        $this->assertEquals(11500, $by['Counter 2']['net']);
        $this->assertEquals(3500, $by['Counter 2']['profit']);
        $this->assertEquals($d['totals']['net'], collect($d['staff'])->sum('net'));
        $this->assertEquals(['card' => 6500.0, 'nagad' => 5000.0], collect($by['Counter 2']['methods'])->pluck('total', 'mode')->all());
        $this->assertArrayNotHasKey('staff', SalesSummary::build([$this->shop->id], $today, $today, true));

        Tenancy::clear();
        $this->actingAs($this->owner)->get(route('app.shoe.sales'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('data.staff', 2));
    }

    public function test_article_letter_follows_the_category(): void
    {
        $this->make();
        Tenancy::set($this->shop->id);
        $this->assertSame(['prefix' => 'L-', 'name' => 'L-'], ShoeProductService::nextArticleName('Ladies'));
        $this->assertSame(['prefix' => 'B-', 'name' => 'B-'], ShoeProductService::nextArticleName('Baby'));
        $this->assertSame(['prefix' => 'G-', 'name' => 'G-502'], ShoeProductService::nextArticleName('Gents'));
        $this->assertSame(['prefix' => 'A-', 'name' => 'A-'], ShoeProductService::nextArticleName('Accessories'));
        $this->assertSame(['prefix' => '', 'name' => ''], ShoeProductService::nextArticleName('Offer'));
        Product::create(['name' => 'L-0099', 'price' => 1, 'cost' => 1, 'stock' => 0]);
        $this->assertSame('L-0100', ShoeProductService::nextArticleName('Ladies')['name']);

        $ladies = ProductCategory::where('name', 'Ladies')->firstOrFail();
        Tenancy::clear();
        $this->actingAs($this->owner)->getJson(route('app.shoe.products.nextName', ['category_id' => $ladies->id]))
            ->assertOk()->assertJson(['name' => 'L-0100']);
    }

    public function test_the_article_letter_route_is_closed_without_the_switch(): void
    {
        $this->make(false);
        Tenancy::clear();

        $this->actingAs($this->owner)->getJson(route('app.shoe.products.nextName'))->assertNotFound();
    }

    public function test_the_big_sticker_comes_with_the_switch_only(): void
    {
        $this->make();
        $settings = $this->shop->fresh()->labelSettings();
        $this->assertSame('big', $settings['template']);
        $this->assertFalse($settings['show_barcode_number']);
        $this->assertSame('custom', $settings['size']);
        $this->assertEquals(50, $settings['custom_width_mm']);
        $this->assertEquals(30, $settings['custom_height_mm']);

        $this->shop->features()->detach(Feature::where('key', 'shoe_label_big')->value('id'));
        $this->assertSame('classic', Shop::withoutGlobalScopes()->find($this->shop->id)->labelSettings()['template']);
    }

    public function test_the_new_switches_are_not_given_to_a_plain_shoe_outlet(): void
    {
        $this->make(false);
        $keys = $this->shop->features()->pluck('key')->all();

        foreach (['shoe_theme_orange', 'shoe_clean_pos', 'pay_bank_card', 'shoe_free_price', 'khata_sale_profit', 'shoe_label_big', 'shoe_article_prefix', 'shoe_staff_sales'] as $key) {
            $this->assertNotContains($key, $keys);
        }
    }
}
