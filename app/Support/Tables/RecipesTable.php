<?php

namespace App\Support\Tables;

use App\Models\ProductCategory;
use App\Models\ProductRecipe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Every recipe line: which dish uses how much of which ingredient, and what that costs — with the dish's whole recipe cost beside it. */
class RecipesTable extends TableDefinition
{
    private const LINE_COST = '(product_recipes.qty_per_unit * ingredients.cost)';

    private const TOTAL = '(select coalesce(sum(r2.qty_per_unit * i2.cost), 0) from product_recipes r2 join ingredients i2 on i2.id = r2.ingredient_id where r2.product_id = product_recipes.product_id)';

    public function key(): string
    {
        return 'recipes';
    }

    public function title(): array
    {
        return ['bn' => 'রেসিপি তালিকা', 'en' => 'Recipes'];
    }

    public function description(): array
    {
        return ['bn' => 'কোন খাবারে কোন উপাদান কত লাগে ও তার খরচ', 'en' => 'Which dish uses how much of which ingredient, and the cost'];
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
        return 'ingredient_tracking';
    }

    public function columns(): array
    {
        return [
            ['key' => 'food', 'bn' => 'খাবার', 'en' => 'Food item', 'type' => 'text', 'sort' => 'products.name'],
            ['key' => 'ingredient', 'bn' => 'উপাদান', 'en' => 'Ingredient', 'type' => 'text', 'sort' => 'ingredients.name'],
            ['key' => 'qty', 'bn' => 'প্রয়োজনীয় পরিমাণ', 'en' => 'Required quantity', 'type' => 'number', 'sort' => 'product_recipes.qty_per_unit'],
            ['key' => 'unit', 'bn' => 'একক', 'en' => 'Unit', 'type' => 'text'],
            ['key' => 'unit_cost', 'bn' => 'ইউনিট খরচ', 'en' => 'Unit cost', 'type' => 'money', 'sort' => 'ingredients.cost', 'hidden' => true],
            ['key' => 'line_cost', 'bn' => 'উপাদানের খরচ', 'en' => 'Ingredient cost', 'type' => 'money', 'sort' => self::LINE_COST],
            ['key' => 'total', 'bn' => 'পুরো রেসিপির খরচ', 'en' => 'Total recipe cost', 'type' => 'money', 'sort' => self::TOTAL],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return ProductRecipe::withoutGlobalScopes()->whereIn('product_recipes.shop_id', $shopIds)
            ->join('products', 'products.id', '=', 'product_recipes.product_id')
            ->join('ingredients', 'ingredients.id', '=', 'product_recipes.ingredient_id')
            ->select('product_recipes.*', 'products.name as food_name', 'ingredients.name as ingredient_name', 'ingredients.unit as ingredient_unit', 'ingredients.cost as ingredient_cost')
            ->selectRaw(self::TOTAL.' as recipe_total');
    }

    public function searchable(): array
    {
        return ['products.name', 'products.name_en', 'ingredients.name'];
    }

    public function defaultSort(): array
    {
        return ['food', 'asc'];
    }

    public function filters(array $shopIds): array
    {
        $cats = ProductCategory::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);

        return [['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'options' => $cats->map(fn ($c) => ['value' => (string) $c->id, 'bn' => $c->name, 'en' => $c->name])->all()]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'category') {
            $q->where('products.category_id', (int) $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $units = ['kg' => 'কেজি', 'gram' => 'গ্রাম', 'liter' => 'লিটার', 'ml' => 'মি.লি.', 'piece' => 'পিস', 'packet' => 'প্যাকেট'];

        return $records->map(fn ($r) => [
            '_id' => $r->id,
            'food' => $r->food_name,
            'ingredient' => $r->ingredient_name,
            'qty' => round((float) $r->qty_per_unit, 3),
            'unit' => $units[$r->ingredient_unit] ?? $r->ingredient_unit,
            'unit_cost' => (float) $r->ingredient_cost,
            'line_cost' => round((float) $r->qty_per_unit * (float) $r->ingredient_cost, 2),
            'total' => round((float) $r->recipe_total, 2),
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum('.self::LINE_COST.'), 0) as cost']);

        return ['food' => (int) $t->n.' লাইন', 'line_cost' => round((float) $t->cost, 2)];
    }
}
