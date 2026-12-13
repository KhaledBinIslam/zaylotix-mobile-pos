<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Feature;
use App\Models\JewelleryItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JewelleryTest extends TestCase
{
    use RefreshDatabase;

    private function shop(array $features = ['jewellery'], string $phone = '01700000901'): array
    {
        (new FeatureSeeder)->run();
        $shop = Shop::create(['name' => 'Gold '.$phone, 'phone' => $phone, 'status' => 'active', 'subscription_expiry' => now()->addMonth()->toDateString(), 'onboarded_at' => now()]);
        $shop->features()->sync(Feature::whereIn('key', $features)->pluck('id'));
        $owner = User::create(['shop_id' => $shop->id, 'name' => 'Owner', 'phone' => $phone, 'password' => 'secret123', 'role' => 'owner']);

        return [$shop, $owner];
    }

    /** every request starts clean, as on a real server */
    private function as(User $user): static
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user);
    }

    private function rate(User $owner, int $rate, string $grade = '22'): void
    {
        $this->as($owner)->post(route('app.jewellery.rates'), ['rates' => [['metal' => 'gold', 'grade' => $grade, 'rate' => $rate]]])->assertSessionHasNoErrors();
    }

    private function piece(array $extra = []): array
    {
        return $extra + ['title' => 'নেকলেস', 'metal' => 'gold', 'grade' => '22', 'vori' => 1, 'anna' => 8, 'making_charge' => 5000, 'stone_charge' => 1000, 'qty' => 2];
    }

    public function test_a_piece_is_priced_from_its_weight_and_a_new_rate_reprices_it(): void
    {
        [, $owner] = $this->shop();
        $this->rate($owner, 200000);
        $this->as($owner)->post(route('app.jewellery.store'), $this->piece())->assertSessionHasNoErrors();

        $item = JewelleryItem::withoutGlobalScopes()->firstOrFail();
        $product = Product::withoutGlobalScopes()->findOrFail($item->product_id);
        $this->assertSame(1440, $item->weight_points);
        $this->assertSame(306000.0, (float) $product->price); // 1.5 vori x 2,00,000 + 5000 + 1000
        $this->assertSame(301000.0, (float) $product->cost);  // metal + stone at that rate
        $this->assertSame(2.0, (float) $product->stock);
        $this->assertStringContainsString('22K · 1 ভরি 8 আনা', $product->name);

        $this->rate($owner, 210000);
        $this->assertSame(321000.0, (float) $product->fresh()->price);
        $this->assertSame(301000.0, (float) $product->fresh()->cost, 'what the shop paid does not move with the market');
    }

    public function test_correcting_the_weight_renames_and_reprices(): void
    {
        [, $owner] = $this->shop();
        $this->rate($owner, 192000);
        $this->as($owner)->post(route('app.jewellery.store'), $this->piece(['making_charge' => 0, 'stone_charge' => 0]))->assertSessionHasNoErrors();
        $item = JewelleryItem::withoutGlobalScopes()->firstOrFail();

        $this->as($owner)->put(route('app.jewellery.update', $item->id), ['title' => 'হার', 'anna' => 8, 'making_charge' => 100])->assertSessionHasNoErrors();

        $product = Product::withoutGlobalScopes()->findOrFail($item->product_id);
        $this->assertSame(96100.0, (float) $product->price);
        $this->assertStringStartsWith('হার JW-1001 (22K · 8 আনা)', $product->name);
    }

    public function test_no_rate_no_weight_and_no_feature_are_refused(): void
    {
        [, $owner] = $this->shop();
        $this->as($owner)->post(route('app.jewellery.store'), $this->piece())->assertSessionHasErrors('grade');
        $this->rate($owner, 200000);
        $this->as($owner)->post(route('app.jewellery.store'), $this->piece(['vori' => 0, 'anna' => 0]))->assertSessionHasErrors('vori');
        $this->assertSame(0, Product::withoutGlobalScopes()->count());

        [, $other] = $this->shop([], '01700000902');
        $this->as($other)->get(route('app.jewellery.index'))->assertForbidden();
        $this->as($other)->get(route('app.jewellery.calculator'))->assertForbidden();
        $this->as($other)->post(route('app.jewellery.rates'), ['rates' => [['metal' => 'gold', 'grade' => '22', 'rate' => 1]]])->assertForbidden();
    }

    public function test_one_shop_never_sees_or_reprices_another_shops_pieces(): void
    {
        [, $a] = $this->shop();
        [, $b] = $this->shop(['jewellery'], '01700000903');
        $this->rate($a, 200000);
        $this->as($a)->post(route('app.jewellery.store'), $this->piece())->assertSessionHasNoErrors();
        $item = JewelleryItem::withoutGlobalScopes()->firstOrFail();

        $this->rate($b, 100000);
        $this->assertSame(306000.0, (float) Product::withoutGlobalScopes()->findOrFail($item->product_id)->price);
        $this->as($b)->put(route('app.jewellery.update', $item->id), ['title' => 'x', 'anna' => 1])->assertNotFound();
        $this->as($b)->get(route('app.jewellery.index'))->assertOk()->assertInertia(fn ($p) => $p->where('items.total', 0));
    }

    public function test_the_demo_command_builds_both_shops_once(): void
    {
        $this->artisan('shop:setup-jewellery-demo', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Shop::withoutGlobalScopes()->count());

        $this->artisan('shop:setup-jewellery-demo')->assertSuccessful();
        $orn = Shop::withoutGlobalScopes()->where('phone', '01800000601')->firstOrFail();
        $gold = Shop::withoutGlobalScopes()->where('phone', '01800000602')->firstOrFail();
        $count = fn (string $model, Shop $s) => $model::withoutGlobalScopes()->where('shop_id', $s->id)->count();

        $this->assertSame(224, $count(Product::class, $orn));
        $this->assertGreaterThan(800, $count(ProductVariant::class, $orn));
        $this->assertGreaterThan(20000, (int) Product::withoutGlobalScopes()->where('shop_id', $orn->id)->sum('stock'));
        $this->assertSame(380, $count(JewelleryItem::class, $gold));
        foreach ([$orn, $gold] as $s) {
            $this->assertSame(13, $count(Sale::class, $s));
            $this->assertSame(2, $count(Booking::class, $s));
        }
        $this->assertTrue($gold->fresh()->hasFeature('jewellery'));
        $this->assertFalse($orn->fresh()->hasFeature('jewellery'));

        // a second run changes nothing
        $snapshot = fn () => [(float) Product::withoutGlobalScopes()->sum('stock'), Sale::withoutGlobalScopes()->count(), Product::withoutGlobalScopes()->count()];
        $before = $snapshot();
        $this->artisan('shop:setup-jewellery-demo')->assertSuccessful();
        $this->assertSame($before, $snapshot());
    }

    public function test_the_demo_command_leaves_somebody_elses_shop_alone(): void
    {
        [$shop] = $this->shop([], '01800000601');
        $this->artisan('shop:setup-jewellery-demo', ['--only' => 'ornaments'])->assertFailed();
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }
}
