<?php

namespace App\Support\Tables;

use App\Models\Ingredient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Ingredient stock: what is on hand and what it is worth, plus — for the chosen period — what was bought and what the
 * recipes say the sold dishes used, and what was written off as wasted (spoiled, expired, spilled …). The app does not log each
 * deduction, so "consumed" is the recipe-based figure; wastage is the recorded write-offs.
 */
class IngredientsTable extends TableDefinition
{
    private const BEFORE = '0001-01-01';

    private const AFTER = '9999-12-31';

    public function key(): string
    {
        return 'ingredients';
    }

    public function title(): array
    {
        return ['bn' => 'উপাদানের স্টক', 'en' => 'Ingredient stock'];
    }

    public function description(): array
    {
        return ['bn' => 'কত স্টক আছে, কত টাকার, এই সময়ে কত কেনা ও রেসিপি অনুযায়ী কত লেগেছে', 'en' => 'Stock on hand, value, bought and recipe-based usage in the period'];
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

    public function showsDateFilter(): bool
    {
        return true;
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'bn' => 'উপাদান', 'en' => 'Ingredient', 'type' => 'text', 'sort' => 'ingredients.name'],
            ['key' => 'unit', 'bn' => 'একক', 'en' => 'Unit', 'type' => 'text', 'sort' => 'ingredients.unit'],
            ['key' => 'purchased', 'bn' => 'কেনা (সময়কাল)', 'en' => 'Purchased', 'type' => 'number', 'sort' => 'purchased_qty'],
            ['key' => 'consumed', 'bn' => 'ব্যবহার (রেসিপি অনুযায়ী)', 'en' => 'Used (by recipe)', 'type' => 'number', 'sort' => 'consumed_qty'],
            ['key' => 'wasted', 'bn' => 'নষ্ট (সময়কাল)', 'en' => 'Wasted', 'type' => 'number', 'sort' => 'wasted_qty'],
            ['key' => 'waste_loss', 'bn' => 'নষ্টের ক্ষতি', 'en' => 'Wastage loss', 'type' => 'money', 'sort' => 'wasted_loss'],
            ['key' => 'stock', 'bn' => 'বর্তমান স্টক', 'en' => 'Current stock', 'type' => 'number', 'sort' => 'ingredients.stock'],
            ['key' => 'cost', 'bn' => 'ইউনিট খরচ', 'en' => 'Unit cost', 'type' => 'money', 'sort' => 'ingredients.cost'],
            ['key' => 'value', 'bn' => 'স্টক মূল্য', 'en' => 'Stock value', 'type' => 'money', 'sort' => '(ingredients.stock * ingredients.cost)'],
            ['key' => 'reorder', 'bn' => 'রিঅর্ডার পয়েন্ট', 'en' => 'Reorder point', 'type' => 'number', 'sort' => 'ingredients.reorder_point', 'hidden' => true],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'type' => 'badge'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        [$from, $to] = $this->range($request);
        $from ??= self::BEFORE;
        $to ??= self::AFTER;

        return Ingredient::withoutGlobalScopes()->whereIn('ingredients.shop_id', $shopIds)
            ->select('ingredients.*')
            ->selectRaw("(select coalesce(sum(p.qty), 0) from purchases p where p.ingredient_id = ingredients.id and p.status = 'received' and p.date >= ? and p.date <= ?) as purchased_qty", [$from, $to])
            ->selectRaw('(select coalesce(sum(si.qty * r.qty_per_unit), 0) from sale_items si join sales s on s.id = si.sale_id join product_recipes r on r.product_id = si.product_id where r.ingredient_id = ingredients.id and s.voided_at is null and s.counted_in_reports = 1 and s.date >= ? and s.date <= ?) as consumed_qty', [$from, $to])
            ->selectRaw('(select coalesce(sum(w.qty), 0) from ingredient_wastes w where w.ingredient_id = ingredients.id and w.date >= ? and w.date <= ?) as wasted_qty', [$from, $to])
            ->selectRaw('(select coalesce(sum(w2.loss), 0) from ingredient_wastes w2 where w2.ingredient_id = ingredients.id and w2.date >= ? and w2.date <= ?) as wasted_loss', [$from, $to]);
    }

    public function searchable(): array
    {
        return ['ingredients.name'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'options' => [['value' => 'out', 'bn' => 'শেষ', 'en' => 'Out of stock'], ['value' => 'low', 'bn' => 'কম', 'en' => 'Low'], ['value' => 'ok', 'bn' => 'ঠিক আছে', 'en' => 'OK']]]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key !== 'status') {
            return;
        }
        match ($value) {
            'out' => $q->where('ingredients.stock', '<=', 0),
            'low' => $q->where('ingredients.stock', '>', 0)->whereNotNull('ingredients.reorder_point')->whereColumn('ingredients.stock', '<=', 'ingredients.reorder_point'),
            'ok' => $q->where('ingredients.stock', '>', 0)->where(fn ($w) => $w->whereNull('ingredients.reorder_point')->orWhereColumn('ingredients.stock', '>', 'ingredients.reorder_point')),
            default => null,
        };
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $units = ['kg' => 'কেজি', 'gram' => 'গ্রাম', 'liter' => 'লিটার', 'ml' => 'মি.লি.', 'piece' => 'পিস', 'packet' => 'প্যাকেট'];

        return $records->map(function ($i) use ($units) {
            $stock = (float) $i->stock;
            $low = $i->reorder_point !== null && $stock <= (float) $i->reorder_point;
            $status = $stock <= 0 ? ['v' => 'শেষ', 'badge' => 'red'] : ($low ? ['v' => 'কম', 'badge' => 'amber'] : ['v' => 'ঠিক আছে', 'badge' => 'green']);

            return [
                '_id' => $i->id,
                'name' => $i->name,
                'unit' => $units[$i->unit] ?? $i->unit,
                'purchased' => round((float) $i->purchased_qty, 3),
                'consumed' => round((float) $i->consumed_qty, 3),
                'wasted' => round((float) $i->wasted_qty, 3),
                'waste_loss' => round((float) $i->wasted_loss, 2),
                'stock' => round($stock, 3),
                'cost' => (float) $i->cost,
                'value' => round($stock * (float) $i->cost, 2),
                'reorder' => $i->reorder_point !== null ? (float) $i->reorder_point : null,
                'status' => $status,
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(ingredients.stock * ingredients.cost), 0) as value']);

        return ['name' => (int) $t->n.' টি উপাদান', 'value' => round((float) $t->value, 2)];
    }
}
