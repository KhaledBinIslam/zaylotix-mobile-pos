<?php

namespace App\Support;

use App\Models\Ingredient;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * The kitchen/back-office half of the demo restaurant (see Console\Commands\SetupDemoRestaurant): ingredients with units and
 * prices, a recipe for every dish (whose cost becomes the dish's cost), supplier purchases that follow what was really sold,
 * own delivery riders, online orders from several channels and the cash each rider hands in. Everything uses the tables the
 * real screens use, so Ingredients, Recipes, Purchases, Suppliers, Online Orders and Couriers all show real, consistent data.
 */
class DemoRestaurantBackOffice
{
    /** name => [unit, cost per unit, stock, reorder point, supplier group] */
    public const INGREDIENTS = [
        'বাসমতি চাল' => ['kg', 150, 85, 40, 'dry'], 'পোলাওয়ের চাল' => ['kg', 170, 60, 30, 'dry'], 'মিনিকেট চাল' => ['kg', 70, 140, 60, 'dry'],
        'মুরগি' => ['kg', 190, 38, 30, 'poultry'], 'ডিম' => ['piece', 13, 220, 150, 'poultry'], 'গরুর মাংস' => ['kg', 780, 34, 25, 'meat'],
        'খাসির মাংস' => ['kg', 1150, 18, 15, 'meat'], 'ইলিশ মাছ' => ['kg', 1500, 9, 12, 'meat'], 'রুই মাছ' => ['kg', 380, 22, 12, 'meat'],
        'সয়াবিন তেল' => ['liter', 175, 70, 40, 'dry'], 'ঘি' => ['kg', 800, 9, 6, 'dry'], 'পেঁয়াজ' => ['kg', 60, 55, 40, 'veg'],
        'রসুন' => ['kg', 220, 8, 6, 'veg'], 'আদা' => ['kg', 200, 6, 5, 'veg'], 'কাঁচা মরিচ' => ['kg', 120, 4, 5, 'veg'], 'আলু' => ['kg', 40, 90, 50, 'veg'],
        'মিক্স সবজি' => ['kg', 70, 28, 20, 'veg'], 'টমেটো' => ['kg', 80, 12, 10, 'veg'], 'শসা/সালাদ' => ['kg', 60, 10, 8, 'veg'], 'লেবু' => ['piece', 8, 90, 60, 'veg'],
        'ময়দা' => ['kg', 65, 110, 60, 'dry'], 'বার্গার বান' => ['piece', 12, 140, 80, 'dry'], 'চিজ স্লাইস' => ['piece', 18, 180, 100, 'dry'],
        'মেয়োনেজ/সস' => ['liter', 220, 14, 10, 'dry'], 'বিরিয়ানি মসলা' => ['kg', 600, 7, 5, 'dry'], 'মসলা মিক্স' => ['kg', 450, 12, 8, 'dry'],
        'টক দই' => ['kg', 140, 25, 20, 'dry'], 'দুধ' => ['liter', 95, 40, 30, 'dry'], 'চিনি' => ['kg', 125, 45, 25, 'dry'], 'চা পাতা' => ['kg', 600, 6, 4, 'dry'],
        'কফি' => ['kg', 1800, 2, 2, 'dry'], 'ডাল' => ['kg', 130, 40, 25, 'dry'], 'নুডলস' => ['kg', 130, 20, 15, 'dry'], 'আমের পাল্প' => ['kg', 220, 14, 10, 'dry'],
        'কোল্ড ড্রিংকস (৫০০ মি.লি.)' => ['piece', 28, 240, 120, 'dry'], 'মিনারেল ওয়াটার (৫০০ মি.লি.)' => ['piece', 12, 300, 150, 'dry'],
        'আইসক্রিম' => ['liter', 300, 10, 8, 'dry'], 'পাপড় প্যাকেট' => ['piece', 4, 400, 200, 'dry'],
    ];

    /** dish (name_en) => [main ingredient (its quantity is worked out so the dish costs ~40-45% of its price), [[minor ingredient, qty], ...]] */
    public const RECIPES = [
        'Kacchi Biryani' => ['খাসির মাংস', [['বাসমতি চাল', 0.15], ['ঘি', 0.02], ['পেঁয়াজ', 0.06], ['বিরিয়ানি মসলা', 0.02], ['টক দই', 0.05]]],
        'Chicken Biryani' => ['মুরগি', [['বাসমতি চাল', 0.15], ['সয়াবিন তেল', 0.03], ['পেঁয়াজ', 0.06], ['বিরিয়ানি মসলা', 0.02]]],
        'Morog Polao' => ['মুরগি', [['পোলাওয়ের চাল', 0.15], ['ঘি', 0.02], ['পেঁয়াজ', 0.05], ['দুধ', 0.05]]],
        'Tehari' => ['গরুর মাংস', [['পোলাওয়ের চাল', 0.15], ['সয়াবিন তেল', 0.03], ['পেঁয়াজ', 0.05], ['মসলা মিক্স', 0.01]]],
        'Khichuri' => ['মিনিকেট চাল', [['ডাল', 0.05], ['সয়াবিন তেল', 0.02], ['পেঁয়াজ', 0.03]]],
        'Plain Rice' => ['মিনিকেট চাল', []],
        'Beef Bhuna' => ['গরুর মাংস', [['পেঁয়াজ', 0.08], ['সয়াবিন তেল', 0.04], ['মসলা মিক্স', 0.02]]],
        'Chicken Rezala' => ['মুরগি', [['টক দই', 0.05], ['পেঁয়াজ', 0.06], ['ঘি', 0.01], ['মসলা মিক্স', 0.015]]],
        'Hilsa Fry' => ['ইলিশ মাছ', [['সয়াবিন তেল', 0.04], ['মসলা মিক্স', 0.01]]],
        'Rui Fish Curry' => ['রুই মাছ', [['পেঁয়াজ', 0.05], ['সয়াবিন তেল', 0.03], ['মসলা মিক্স', 0.015]]],
        'Dal' => ['ডাল', [['পেঁয়াজ', 0.02], ['সয়াবিন তেল', 0.01]]],
        'Mixed Veg' => ['মিক্স সবজি', [['সয়াবিন তেল', 0.02], ['পেঁয়াজ', 0.03]]],
        'Beef Kabab' => ['গরুর মাংস', [['পেঁয়াজ', 0.03], ['মসলা মিক্স', 0.01], ['সয়াবিন তেল', 0.02]]],
        'Chicken Grill Half' => ['মুরগি', [['মসলা মিক্স', 0.02], ['টক দই', 0.04], ['সয়াবিন তেল', 0.02]]],
        'Chicken Tikka' => ['মুরগি', [['টক দই', 0.05], ['মসলা মিক্স', 0.02]]],
        'Seekh Kabab' => ['গরুর মাংস', [['পেঁয়াজ', 0.03], ['মসলা মিক্স', 0.015]]],
        'Tandoori Roti' => ['ময়দা', [['সয়াবিন তেল', 0.005]]],
        'Naan' => ['ময়দা', [['টক দই', 0.02], ['সয়াবিন তেল', 0.01]]],
        'Chicken Burger' => ['মুরগি', [['বার্গার বান', 1], ['চিজ স্লাইস', 1], ['মেয়োনেজ/সস', 0.02], ['সয়াবিন তেল', 0.02]]],
        'Beef Burger' => ['গরুর মাংস', [['বার্গার বান', 1], ['চিজ স্লাইস', 1], ['মেয়োনেজ/সস', 0.02]]],
        'French Fries' => ['আলু', [['সয়াবিন তেল', 0.06]]],
        'Chicken Nuggets' => ['মুরগি', [['ময়দা', 0.03], ['সয়াবিন তেল', 0.05]]],
        'Pizza 8 inch' => ['মুরগি', [['ময়দা', 0.15], ['চিজ স্লাইস', 3], ['টমেটো', 0.05]]],
        'Chicken Shawarma' => ['মুরগি', [['ময়দা', 0.05], ['মেয়োনেজ/সস', 0.03], ['টমেটো', 0.03], ['পেঁয়াজ', 0.02]]],
        'Chowmein' => ['নুডলস', [['মুরগি', 0.05], ['সয়াবিন তেল', 0.02], ['মিক্স সবজি', 0.05]]],
        'Chicken Fried Rice' => ['মুরগি', [['বাসমতি চাল', 0.15], ['ডিম', 1], ['সয়াবিন তেল', 0.03]]],
        'Thai Soup' => ['মুরগি', [['মিক্স সবজি', 0.05], ['ডিম', 1]]],
        'Chilli Chicken' => ['মুরগি', [['সয়াবিন তেল', 0.03], ['কাঁচা মরিচ', 0.02], ['পেঁয়াজ', 0.04]]],
        'Porota & Egg' => ['ময়দা', [['ডিম', 1], ['সয়াবিন তেল', 0.02]]],
        'Halua Ruti' => ['ময়দা', [['চিনি', 0.03], ['ঘি', 0.01]]],
        'Breakfast Khichuri' => ['মিনিকেট চাল', [['ডাল', 0.04], ['ডিম', 1]]],
        'Cold Drink 500ml' => ['কোল্ড ড্রিংকস (৫০০ মি.লি.)', []],
        'Mineral Water' => ['মিনারেল ওয়াটার (৫০০ মি.লি.)', []],
        'Borhani' => ['টক দই', [['মসলা মিক্স', 0.005], ['কাঁচা মরিচ', 0.005]]],
        'Lassi' => ['টক দই', [['চিনি', 0.02]]],
        'Fresh Lemonade' => ['লেবু', [['চিনি', 0.03]]],
        'Tea' => ['চা পাতা', [['দুধ', 0.05], ['চিনি', 0.02]]],
        'Coffee' => ['কফি', [['দুধ', 0.1], ['চিনি', 0.02]]],
        'Mango Juice' => ['আমের পাল্প', [['চিনি', 0.02]]],
        'Firni' => ['দুধ', [['পোলাওয়ের চাল', 0.02], ['চিনি', 0.03]]],
        'Sweet Yogurt' => ['টক দই', [['চিনি', 0.03]]],
        'Roshmalai' => ['দুধ', [['চিনি', 0.04]]],
        'Gulab Jamun' => ['দুধ', [['চিনি', 0.05], ['ময়দা', 0.02]]],
        'Ice Cream' => ['আইসক্রিম', []],
        'Salad' => ['শসা/সালাদ', []],
        'Papad' => ['পাপড় প্যাকেট', []],
    ];

    public const CHANNELS = [
        ['ফেসবুক পেজ', 'facebook', 'FB', 45], ['ওয়েবসাইট অর্ডার', 'website', 'WEB', 30], ['হোয়াটসঅ্যাপ', 'whatsapp', 'WA', 15], ['ফুডপান্ডা (ডেলিভারি অ্যাপ)', 'other', 'FP', 10],
    ];

    public const RIDERS = [['রনি (রাইডার)', 40], ['সোহেল (রাইডার)', 40], ['তানভীর (রাইডার)', 40], ['মিঠুন (রাইডার)', 45]];

    /** @return array<string,Ingredient> by name */
    public static function seedIngredients(Shop $shop): array
    {
        $out = [];
        foreach (self::INGREDIENTS as $name => [$unit, $cost, $stock, $reorder]) {
            $out[$name] = Ingredient::updateOrCreate(['shop_id' => $shop->id, 'name' => $name], ['unit' => $unit, 'cost' => $cost, 'stock' => $stock, 'reorder_point' => $reorder]);
        }

        return $out;
    }

    /**
     * Writes every dish's recipe and sets the dish's cost to the recipe's cost. The main ingredient's quantity is worked out so
     * the dish costs about 42% of its price (a typical restaurant food cost); a single-unit main (a bottle, a piece) keeps its 1.
     */
    public static function seedRecipes(Shop $shop, array $menu, array $ingredients): void
    {
        DB::table('product_recipes')->where('shop_id', $shop->id)->delete();
        foreach ($menu as $m) {
            $p = $m['p'];
            $def = self::RECIPES[$p->name_en] ?? null;
            if (! $def) {
                continue;
            }
            [$mainName, $minor] = $def;
            $main = $ingredients[$mainName];
            $minorCost = 0.0;
            foreach ($minor as [$n, $q]) {
                $minorCost += $q * (float) $ingredients[$n]->cost;
            }
            $mainQty = in_array($main->unit, ['piece'], true) && $mainName !== 'লেবু' && $mainName !== 'ডিম' && ! str_contains($mainName, 'আইসক্রিম')
                ? 1.0
                : max(0.02, round(($p->price * 0.42 - $minorCost) / max(1, (float) $main->cost), 3));
            if ($main->unit === 'liter' && $mainName === 'আইসক্রিম') {
                $mainQty = 0.1;
            }
            if ($mainName === 'লেবু') {
                $mainQty = 1.0;
            }
            $rows = [[$main->id, $mainQty]];
            $total = $mainQty * (float) $main->cost;
            foreach ($minor as [$n, $q]) {
                $rows[] = [$ingredients[$n]->id, $q];
                $total += $q * (float) $ingredients[$n]->cost;
            }
            foreach ($rows as [$ingId, $qty]) {
                DB::table('product_recipes')->insert(['shop_id' => $shop->id, 'product_id' => $p->id, 'ingredient_id' => $ingId, 'qty_per_unit' => $qty, 'created_at' => now(), 'updated_at' => now()]);
            }
            $p->forceFill(['cost' => round($total, 2)])->save();
        }
    }

    public static function seedRiders(Shop $shop): array
    {
        $ids = [];
        foreach (self::RIDERS as [$name, $perDelivery]) {
            $c = \App\Models\Courier::firstOrCreate(['shop_id' => $shop->id, 'name' => $name], ['charge_type' => 'flat', 'charge_config' => ['amount' => $perDelivery], 'cod_fee_percent' => 0, 'return_charge' => 0, 'active' => true]);
            $ids[] = ['id' => $c->id, 'fee' => $perDelivery];
        }

        return $ids;
    }

    public static function seedChannels(Shop $shop, array $riders): array
    {
        $out = [];
        foreach (self::CHANNELS as [$name, $type, $prefix, $weight]) {
            $ch = \App\Models\SalesChannel::firstOrCreate(['shop_id' => $shop->id, 'name' => $name], ['platform_type' => $type, 'active' => true, 'order_prefix' => $prefix, 'default_courier_id' => $riders[0]['id'] ?? null, 'platform_fee_percent' => $type === 'other' ? 25 : 0, 'gateway_fee_percent' => $type === 'website' ? 1.5 : 0, 'overhead_allocation_percent' => 0]);
            $out[] = ['id' => $ch->id, 'prefix' => $prefix, 'weight' => $weight, 'name' => $name];
        }

        return $out;
    }
}
