<?php

namespace App\Support\Tables;

use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Every purchase (ingredients and goods) with the supplier, what it cost, what was paid at purchase and what was left on credit. */
class PurchasesTable extends TableDefinition
{
    public function key(): string
    {
        return 'purchases';
    }

    public function title(): array
    {
        return ['bn' => 'ক্রয়ের তালিকা', 'en' => 'Purchases'];
    }

    public function description(): array
    {
        return ['bn' => 'সাপ্লায়ার থেকে কেনা উপাদান ও মাল — কত দিলেন, কত বাকি', 'en' => 'Ingredient and goods purchases: paid and credit'];
    }

    public function group(): string
    {
        return 'purchase';
    }

    public function permission(): ?string
    {
        return 'purchases';
    }

    public function feature(): ?string
    {
        return 'purchases';
    }

    public function columns(): array
    {
        return [
            ['key' => 'ref', 'bn' => 'ক্রয় আইডি', 'en' => 'Purchase ID', 'type' => 'text', 'sort' => 'purchases.id'],
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'purchases.date'],
            ['key' => 'supplier', 'bn' => 'সাপ্লায়ার', 'en' => 'Supplier', 'type' => 'text', 'sort' => 'supplier_name'],
            ['key' => 'item', 'bn' => 'আইটেম', 'en' => 'Item', 'type' => 'text'],
            ['key' => 'qty', 'bn' => 'পরিমাণ', 'en' => 'Qty', 'type' => 'number', 'sort' => 'purchases.qty'],
            ['key' => 'amount', 'bn' => 'মোট', 'en' => 'Total', 'type' => 'money', 'sort' => 'purchases.amount'],
            ['key' => 'paid', 'bn' => 'পরিশোধ', 'en' => 'Paid', 'type' => 'money'],
            ['key' => 'due', 'bn' => 'বাকি', 'en' => 'Due', 'type' => 'money'],
            ['key' => 'pay', 'bn' => 'পেমেন্ট স্ট্যাটাস', 'en' => 'Payment status', 'type' => 'badge'],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'type' => 'badge', 'sort' => 'purchases.status'],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return Purchase::withoutGlobalScopes()->whereIn('purchases.shop_id', $shopIds)
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->leftJoin('ingredients', 'ingredients.id', '=', 'purchases.ingredient_id')
            ->leftJoin('products', 'products.id', '=', 'purchases.product_id')
            ->leftJoin('shops', 'shops.id', '=', 'purchases.shop_id')
            ->select('purchases.*', 'shops.name as branch_name', 'ingredients.name as ingredient_name', 'ingredients.unit as ingredient_unit', 'products.name as product_name')
            ->selectRaw('coalesce(suppliers.name, purchases.supplier) as supplier_name');
    }

    public function searchable(): array
    {
        return ['suppliers.name', 'purchases.supplier', 'ingredients.name', 'products.name', 'purchases.memo'];
    }

    public function dateColumn(): ?string
    {
        return 'purchases.date';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        $suppliers = Supplier::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);

        return [
            ['key' => 'supplier', 'bn' => 'সাপ্লায়ার', 'en' => 'Supplier', 'options' => $suppliers->map(fn ($s) => ['value' => (string) $s->id, 'bn' => $s->name, 'en' => $s->name])->all()],
            ['key' => 'pay', 'bn' => 'পেমেন্ট স্ট্যাটাস', 'en' => 'Payment status', 'options' => [['value' => 'paid', 'bn' => 'পরিশোধিত', 'en' => 'Paid'], ['value' => 'due', 'bn' => 'বাকি', 'en' => 'Due']]],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'options' => [['value' => 'received', 'bn' => 'গৃহীত', 'en' => 'Received'], ['value' => 'pending', 'bn' => 'অপেক্ষমাণ', 'en' => 'Pending']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        match ($key) {
            'supplier' => $q->where('purchases.supplier_id', (int) $value),
            'pay' => $value === 'due' ? $q->where('purchases.method', 'credit') : $q->where('purchases.method', '<>', 'credit'),
            'status' => $q->where('purchases.status', $value),
            default => null,
        };
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($p) {
            $credit = $p->method === 'credit';
            $item = $p->ingredient_name ?: ($p->product_name ?: ($p->memo ?: '—'));
            $unit = $p->ingredient_unit ? ' '.$p->ingredient_unit : '';

            return [
                '_id' => $p->id,
                'ref' => 'PUR-'.$p->id,
                'date' => substr((string) $p->date, 0, 10),
                'supplier' => $p->supplier_name ?: '—',
                'item' => $item,
                'qty' => $p->qty !== null ? rtrim(rtrim(number_format((float) $p->qty, 3, '.', ''), '0'), '.').$unit : '—',
                'amount' => (float) $p->amount,
                'paid' => $credit ? 0.0 : (float) $p->amount,
                'due' => $credit ? (float) $p->amount : 0.0,
                'pay' => $credit ? ['v' => 'বাকি', 'badge' => 'amber'] : ['v' => $p->method === 'bank' ? 'পরিশোধিত (ব্যাংক)' : 'পরিশোধিত (ক্যাশ)', 'badge' => 'green'],
                'status' => $p->status === 'pending' ? ['v' => 'অপেক্ষমাণ', 'badge' => 'amber'] : ['v' => 'গৃহীত', 'badge' => 'green'],
                'branch' => $p->branch_name,
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(purchases.amount), 0) as total', "coalesce(sum(case when purchases.method = 'credit' then purchases.amount else 0 end), 0) as due"]);

        return ['ref' => (int) $t->n.' টি', 'amount' => (float) $t->total, 'paid' => (float) $t->total - (float) $t->due, 'due' => (float) $t->due];
    }
}
