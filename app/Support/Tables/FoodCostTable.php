<?php

namespace App\Support\Tables;

use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Food cost per dish for a period: how many were sold, what they brought in, what the food in them cost (the cost recorded on the bill
 * line when it was sold) and the resulting food-cost % and profit. Counts every sold line of a live bill, BEFORE refunds — so the
 * total can differ from the Profit & Loss by the refunds of the period (the Profit & Loss nets them out).
 */
class FoodCostTable extends TableDefinition
{
    private const QTY = 'SUM(sale_items.qty)';

    private const REVENUE = 'SUM(sale_items.qty * sale_items.price - sale_items.discount)';

    private const COST = 'SUM(sale_items.qty * sale_items.cost)';

    private const PROFIT = 'SUM((sale_items.price - sale_items.cost) * sale_items.qty - sale_items.discount)';

    private const COST_PCT = '(SUM(sale_items.qty * sale_items.cost) * 1.0) / NULLIF(SUM(sale_items.qty * sale_items.price - sale_items.discount), 0)';

    private const MARGIN_PCT = '(SUM((sale_items.price - sale_items.cost) * sale_items.qty - sale_items.discount) * 1.0) / NULLIF(SUM(sale_items.qty * sale_items.price - sale_items.discount), 0)';

    public function key(): string
    {
        return 'food-cost';
    }

    public function title(): array
    {
        return ['bn' => 'খাবার অনুযায়ী খরচ ও মুনাফা', 'en' => 'Food cost & profit by dish'];
    }

    public function description(): array
    {
        return ['bn' => 'কোন খাবার কত বিক্রি, বিক্রিতে কত টাকা, খাবারের খরচ কত (%) ও মুনাফা কত', 'en' => 'Per dish: quantity sold, revenue, food cost (and %), profit and margin'];
    }

    public function note(): array
    {
        return [
            'bn' => 'বিক্রির সময় বিলের লাইনে যে খরচ লেখা ছিল সেটাই ধরা। ফেরতের আগের হিসাব — তাই মোট P&L-এর সাথে ফেরতের পরিমাণ ব্যবধান হতে পারে।',
            'en' => 'Uses the cost recorded on each bill line when it was sold, before refunds — so the total can differ from the Profit & Loss by the period\'s refunds.',
        ];
    }

    public function group(): string
    {
        return 'kitchen';
    }

    public function permission(): ?string
    {
        return 'reports';
    }

    public function feature(): ?string
    {
        return 'reports';
    }

    public function columns(): array
    {
        return [
            ['key' => 'dish', 'bn' => 'খাবার', 'en' => 'Dish', 'type' => 'text', 'sort' => 'sale_items.product_name'],
            ['key' => 'qty', 'bn' => 'বিক্রি (পরিমাণ)', 'en' => 'Sold', 'type' => 'number', 'sort' => self::QTY],
            ['key' => 'revenue', 'bn' => 'বিক্রির টাকা', 'en' => 'Revenue', 'type' => 'money', 'sort' => self::REVENUE],
            ['key' => 'cost', 'bn' => 'খাবারের খরচ', 'en' => 'Food cost', 'type' => 'money', 'sort' => self::COST],
            ['key' => 'cost_pct', 'bn' => 'খরচ %', 'en' => 'Food cost %', 'type' => 'percent', 'sort' => self::COST_PCT],
            ['key' => 'profit', 'bn' => 'মুনাফা', 'en' => 'Profit', 'type' => 'money', 'sort' => self::PROFIT],
            ['key' => 'margin', 'bn' => 'মার্জিন %', 'en' => 'Margin %', 'type' => 'percent', 'sort' => self::MARGIN_PCT, 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return SaleItem::withoutGlobalScopes()->whereIn('sale_items.shop_id', $shopIds)
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereNull('sales.voided_at')->where('sales.counted_in_reports', true)
            ->groupBy('sale_items.product_name')
            ->selectRaw('sale_items.product_name as dish, '.self::QTY.' as qty, '.self::REVENUE.' as revenue, '.self::COST.' as cost, '.self::PROFIT.' as profit');
    }

    public function searchable(): array
    {
        return ['sale_items.product_name'];
    }

    public function dateColumn(): ?string
    {
        return 'sales.date';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function defaultSort(): array
    {
        return ['revenue', 'desc'];
    }

    public function tieBreaker(Builder $q): ?string
    {
        return 'sale_items.product_name';
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($r) {
            $revenue = (float) $r->revenue;

            return [
                '_id' => md5((string) $r->dish),
                'dish' => $r->dish,
                'qty' => (float) $r->qty,
                'revenue' => round($revenue, 2),
                'cost' => round((float) $r->cost, 2),
                'cost_pct' => $revenue > 0 ? round((float) $r->cost / $revenue * 100, 1) : null,
                'profit' => round((float) $r->profit, 2),
                'margin' => $revenue > 0 ? round((float) $r->profit / $revenue * 100, 1) : null,
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['COUNT(DISTINCT sale_items.product_name) as dishes', self::QTY.' as qty', self::REVENUE.' as revenue', self::COST.' as cost', self::PROFIT.' as profit']);
        $revenue = (float) ($t->revenue ?? 0);

        return [
            'dish' => (int) ($t->dishes ?? 0).' টি খাবার', 'qty' => (float) ($t->qty ?? 0), 'revenue' => round($revenue, 2), 'cost' => round((float) ($t->cost ?? 0), 2),
            'cost_pct' => $revenue > 0 ? round((float) $t->cost / $revenue * 100, 1) : null, 'profit' => round((float) ($t->profit ?? 0), 2),
            'margin' => $revenue > 0 ? round((float) $t->profit / $revenue * 100, 1) : null,
        ];
    }
}
