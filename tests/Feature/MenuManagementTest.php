<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Menu management: dishes as food cards — create, edit (photo, prep time, station, sizes, add-ons), availability, and who may touch them. */
class MenuManagementTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private $cat;

    private function as($user = null)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user ?? $this->owner, 'web');
    }

    private function boot(): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner();
        $this->grantFeature($this->shop, 'restaurant_tables');
        Tenancy::set($this->shop->id);
        $this->cat = ProductCategory::create(['shop_id' => $this->shop->id, 'name' => 'ফাস্ট ফুড', 'name_en' => 'Fast Food', 'emoji' => '🍔']);
        Tenancy::clear();
    }

    private function payload(array $o = []): array
    {
        return array_merge(['name' => 'Chicken Burger', 'name_en' => 'Chicken Burger', 'emoji' => '🍔', 'category_id' => $this->cat->id, 'price' => 180, 'description' => 'Crispy chicken',
            'prep_minutes' => 12, 'kitchen_section' => 'kitchen', 'available' => true,
            'variations' => [['name' => 'Regular', 'price' => 180], ['name' => 'Large', 'price' => 260]], 'addons' => [['name' => 'Extra cheese', 'price' => 20], ['name' => 'Extra sauce', 'price' => 10]]], $o);
    }

    public function test_the_menu_screen_lists_dishes_with_recipe_cost_and_options(): void
    {
        $this->boot();
        $this->as()->post('/app/restaurant/menu', $this->payload())->assertSessionHasNoErrors();
        $dish = Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->first();
        $ing = DB::table('ingredients')->insertGetId(['shop_id' => $this->shop->id, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => 5, 'cost' => 200, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_recipes')->insert(['shop_id' => $this->shop->id, 'product_id' => $dish->id, 'ingredient_id' => $ing, 'qty_per_unit' => 0.25, 'created_at' => now(), 'updated_at' => now()]);

        $p = $this->as()->get('/app/restaurant/menu')->assertOk()->original->getData()['page']['props'];
        $row = $p['items'][0];
        $this->assertSame('Chicken Burger', $row['name']);
        $this->assertEquals(180, $row['price']);
        $this->assertSame(12, $row['prep_minutes']);
        $this->assertSame('kitchen', $row['section']);
        $this->assertTrue($row['available']);
        $this->assertEquals(50.0, $row['recipe_cost'], '0.25 kg x 200');
        $this->assertSame(1, $row['recipe_lines']);
        $this->assertSame(['Regular', 'Large'], collect($row['variations'])->pluck('name')->all());
        $this->assertSame(['Extra cheese', 'Extra sauce'], collect($row['addons'])->pluck('name')->all());
    }

    public function test_a_new_dish_is_created_available_with_its_options_and_a_photo(): void
    {
        $this->boot();
        Storage::fake('public');
        $this->as()->post('/app/restaurant/menu', $this->payload(['photo' => UploadedFile::fake()->image('burger.jpg', 400, 300)]))->assertSessionHasNoErrors();

        $d = Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->firstOrFail();
        $this->assertSame(Product::STOCK_MODE_TOGGLE, $d->stock_mode);
        $this->assertTrue($d->isMarkedAvailable());
        $this->assertTrue((bool) $d->show_in_catalog, 'a dish is on the QR menu by default');
        $this->assertEquals([['name' => 'Regular', 'price' => 180], ['name' => 'Large', 'price' => 260]], $d->menu_variations);
        $this->assertSame(12, $d->prep_minutes);
        Storage::disk('public')->assertExists($d->photo_path);

        // created sold out when asked
        $this->as()->post('/app/restaurant/menu', $this->payload(['name' => 'Fries', 'available' => false, 'variations' => [], 'addons' => []]))->assertSessionHasNoErrors();
        $f = Product::withoutGlobalScopes()->where('name', 'Fries')->firstOrFail();
        $this->assertFalse($f->isMarkedAvailable());
        $this->assertNull($f->menu_variations, 'no options → null, not an empty list');
    }

    public function test_bad_input_is_refused_with_a_message_and_nothing_is_saved(): void
    {
        $this->boot();
        $bad = fn (array $o) => $this->as()->post('/app/restaurant/menu', $this->payload($o));
        $bad(['price' => -5])->assertSessionHasErrors('price');
        $bad(['name' => ''])->assertSessionHasErrors('name');
        $bad(['kitchen_section' => 'garage'])->assertSessionHasErrors('kitchen_section');
        $bad(['prep_minutes' => 9999])->assertSessionHasErrors('prep_minutes');
        $bad(['category_id' => 999999])->assertSessionHasErrors('category_id');
        $bad(['variations' => [['name' => 'Large', 'price' => 200], ['name' => 'large', 'price' => 210]]])->assertSessionHasErrors('variations');
        $bad(['addons' => [['name' => 'Cheese', 'price' => -1]]])->assertSessionHasErrors('addons.0.price');
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->count());

        $this->as()->post('/app/restaurant/menu', $this->payload())->assertSessionHasNoErrors();
        $bad([])->assertSessionHasErrors('name'); // the same name again
    }

    public function test_editing_updates_fields_replaces_options_and_accepts_options_sent_as_json_text(): void
    {
        $this->boot();
        $this->as()->post('/app/restaurant/menu', $this->payload())->assertSessionHasNoErrors();
        $d = Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->firstOrFail();

        $this->as()->post("/app/restaurant/menu/{$d->id}", $this->payload(['price' => 200, 'prep_minutes' => 15, 'kitchen_section' => 'bakery',
            'variations' => json_encode([['name' => 'Single', 'price' => 200]]), 'addons' => json_encode([])]))->assertSessionHasNoErrors();
        $d->refresh();
        $this->assertEquals(200, $d->price);
        $this->assertSame(15, $d->prep_minutes);
        $this->assertSame('bakery', $d->kitchen_section);
        $this->assertEquals([['name' => 'Single', 'price' => 200]], $d->menu_variations);
        $this->assertNull($d->menu_addons);

        // photo replaced then removed
        Storage::fake('public');
        $this->as()->post("/app/restaurant/menu/{$d->id}", $this->payload(['photo' => UploadedFile::fake()->image('a.jpg')]));
        $first = $d->fresh()->photo_path;
        Storage::disk('public')->assertExists($first);
        $this->as()->post("/app/restaurant/menu/{$d->id}", $this->payload(['remove_photo' => true]));
        $this->assertNull($d->fresh()->photo_path);
        Storage::disk('public')->assertMissing($first);
    }

    public function test_availability_switches_an_uncounted_dish_and_refuses_a_counted_one(): void
    {
        $this->boot();
        $this->as()->post('/app/restaurant/menu', $this->payload())->assertSessionHasNoErrors();
        $d = Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->firstOrFail();
        $this->as()->post("/app/restaurant/menu/{$d->id}/availability", ['available' => false])->assertSessionHasNoErrors();
        $this->assertFalse($d->fresh()->isMarkedAvailable());
        $this->as()->post("/app/restaurant/menu/{$d->id}/availability", ['available' => true])->assertSessionHasNoErrors();
        $this->assertTrue($d->fresh()->isMarkedAvailable());

        $d->forceFill(['stock_mode' => Product::STOCK_MODE_TRACKED, 'stock' => 7])->save();
        $this->as()->post("/app/restaurant/menu/{$d->id}/availability", ['available' => false])->assertSessionHasErrors('available');
        $this->assertEquals(7, (float) $d->fresh()->stock, 'a counted dish keeps its count');
    }

    public function test_only_people_with_the_stock_permission_and_the_restaurant_feature_reach_it_and_never_another_shops_dish(): void
    {
        $this->boot();
        $this->as()->post('/app/restaurant/menu', $this->payload())->assertSessionHasNoErrors();
        $d = Product::withoutGlobalScopes()->where('shop_id', $this->shop->id)->firstOrFail();

        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01922222222', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        Tenancy::clear();
        $this->as($cashier)->get('/app/restaurant/menu')->assertStatus(403);
        $this->as($cashier)->post("/app/restaurant/menu/{$d->id}", $this->payload())->assertStatus(403);

        [$other, $otherOwner] = $this->createShopWithOwner();
        $this->grantFeature($other, 'restaurant_tables');
        $this->as($otherOwner)->post("/app/restaurant/menu/{$d->id}", $this->payload(['price' => 1]))->assertStatus(404);
        $this->as($otherOwner)->post("/app/restaurant/menu/{$d->id}/availability", ['available' => false])->assertStatus(404);
        $this->assertEquals(180, $d->fresh()->price);
        $this->assertCount(0, $this->as($otherOwner)->get('/app/restaurant/menu')->original->getData()['page']['props']['items']);

        // a shop without the restaurant feature has no menu screen
        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->as($plainOwner)->get('/app/restaurant/menu')->assertStatus(403);
    }
}
