<?php

namespace App\Support\Tables;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The food menu with each dish's recipe cost, estimated profit and availability. */
class MenuTable extends TableDefinition
{
    private const RECIPE_COST = '(select coalesce(sum(r.qty_per_unit * i.cost), 0) from product_recipes r join ingredients i on i.id = r.ingredient_id where r.product_id = products.id)';

    private const RECIPE_LINES = '(select count(*) from product_recipes r where r.product_id = products.id)';

    /** the cost the profit is worked from: the recipe's cost when there is a recipe, else the dish's own cost */
    private const COST = '(case when '.self::RECIPE_LINES.' > 0 then '.self::RECIPE_COST.' else products.cost end)';

    public function key(): string
    {
        return 'menu';
    }

    public function title(): array
    {
        return ['bn' => 'মেনু ও ফুড কস্ট', 'en' => 'Menu & food cost'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিটি খাবারের দাম, রেসিপি খরচ, সম্ভাব্য লাভ ও আছে/নেই', 'en' => 'Price, recipe cost, estimated profit and availability of every dish'];
    }

    public function group(): string
    {
        return 'kitchen';
    }

    public function permission(): ?string
    {
        return 'stock';
    }

    public function feature(): ?string
    {
        return 'restaurant_tables';
    }

    public function columns(): array
    {
        return [
            ['key' => 'image', 'bn' => 'ছবি', 'en' => 'Image', 'type' => 'image'],
            ['key' => 'name', 'bn' => 'খাবারের নাম', 'en' => 'Food', 'type' => 'text', 'sort' => 'products.name'],
            ['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'type' => 'text', 'sort' => 'category_name'],
            ['key' => 'price', 'bn' => 'বিক্রয় মূল্য', 'en' => 'Selling price', 'type' => 'money', 'sort' => 'products.price'],
            ['key' => 'cost', 'bn' => 'রেসিপি খরচ', 'en' => 'Recipe cost', 'type' => 'money', 'sort' => self::COST],
            ['key' => 'profit', 'bn' => 'সম্ভাব্য লাভ', 'en' => 'Est. profit', 'type' => 'money', 'sort' => '(products.price - '.self::COST.')'],
            ['key' => 'margin', 'bn' => 'ফুড কস্ট %', 'en' => 'Food cost %', 'type' => 'percent', 'sort' => '('.self::COST.' / case when products.price > 0 then products.price else 1 end)'],
            ['key' => 'lines', 'bn' => 'রেসিপির উপাদান', 'en' => 'Ingredients', 'type' => 'number', 'sort' => self::RECIPE_LINES],
            ['key' => 'avail', 'bn' => 'আছে/নেই', 'en' => 'Availability', 'type' => 'badge'],
            ['key' => 'actions', 'bn' => 'অ্যাকশন', 'en' => 'Actions', 'type' => 'actions'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return Product::withoutGlobalScopes()->whereIn('products.shop_id', $shopIds)->whereNull('products.deleted_at')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->select('products.*')->selectRaw('product_categories.name as category_name')
            ->selectRaw(self::RECIPE_COST.' as recipe_cost')->selectRaw(self::RECIPE_LINES.' as recipe_lines');
    }

    public function searchable(): array
    {
        return ['products.name', 'products.name_en', 'product_categories.name'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function filters(array $shopIds): array
    {
        $cats = ProductCategory::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);

        return [
            ['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'options' => $cats->map(fn ($c) => ['value' => (string) $c->id, 'bn' => $c->name, 'en' => $c->name])->all()],
            ['key' => 'recipe', 'bn' => 'রেসিপি', 'en' => 'Recipe', 'options' => [['value' => 'has', 'bn' => 'রেসিপি আছে', 'en' => 'Has recipe'], ['value' => 'none', 'bn' => 'রেসিপি নেই', 'en' => 'No recipe']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'category') {
            $q->where('products.category_id', (int) $value);
        } elseif ($key === 'recipe') {
            $value === 'has' ? $q->whereRaw(self::RECIPE_LINES.' > 0') : $q->whereRaw(self::RECIPE_LINES.' = 0');
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($p) {
            $hasRecipe = (int) $p->recipe_lines > 0;
            $cost = $hasRecipe ? (float) $p->recipe_cost : (float) $p->cost;
            $price = (float) ($p->discount_price ?? $p->price);
            $available = match ($p->stock_mode) {
                Product::STOCK_MODE_TRACKED => (float) $p->stock > 0,
                Product::STOCK_MODE_TOGGLE => $p->isMarkedAvailable(),
                default => true,
            };

            return [
                '_id' => $p->id,
                'image' => ['src' => $p->photo_url, 'emoji' => $p->emoji ?: '🍽'],
                'name' => $p->name,
                'category' => $p->category_name ?: '—',
                'price' => $price,
                'cost' => round($cost, 2),
                'profit' => round($price - $cost, 2),
                'margin' => $price > 0 ? round($cost / $price * 100, 1) : 0.0,
                'lines' => (int) $p->recipe_lines,
                'avail' => $available ? ['v' => 'আছে', 'badge' => 'green'] : ['v' => 'শেষ', 'badge' => 'red'],
                'actions' => [['bn' => 'রেসিপি দেখুন', 'en' => 'View recipe', 'href' => route('app.tables.show', 'recipes').'?q='.urlencode($p->name)]],
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(avg('.self::COST.' / case when products.price > 0 then products.price else 1 end), 0) as avg_cost_pct']);

        return ['name' => (int) $t->n.' টি খাবার', 'margin' => round((float) $t->avg_cost_pct * 100, 1)];
    }
}
