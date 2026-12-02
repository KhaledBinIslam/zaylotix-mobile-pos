<?php

namespace App\Support\Tables;

use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Every bill — dine-in, takeaway, delivery and online — with what was paid and what is still due. Voided bills are listed but never counted in the totals. */
class SalesTable extends TableDefinition
{
    /** what the shop has really received for the bill: cash/bank/bKash tenders, and a cash-on-delivery tender only once the rider has handed it in */
    private const PAID = "(select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = sales.id and (p.method <> 'cod' or exists (select 1 from online_orders oo where oo.sale_id = sales.id and oo.cod_settled_at is not null)))";

    private const LIVE = '(sales.voided_at is null and sales.counted_in_reports = 1)';

    public function key(): string
    {
        return 'sales';
    }

    public function title(): array
    {
        return ['bn' => 'বিক্রয় তালিকা', 'en' => 'Sales'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিটি বিল — ডাইন-ইন, টেকঅ্যাওয়ে, ডেলিভারি, অনলাইন — কত পেয়েছেন আর কত বাকি', 'en' => 'Every bill with what was paid and what is due'];
    }

    public function group(): string
    {
        return 'sales';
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
            ['key' => 'invoice', 'bn' => 'ইনভয়েস', 'en' => 'Invoice', 'type' => 'text', 'sort' => 'sales.id'],
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'sales.date'],
            ['key' => 'order_type', 'bn' => 'অর্ডারের ধরন', 'en' => 'Order type', 'type' => 'text'],
            ['key' => 'customer', 'bn' => 'কাস্টমার', 'en' => 'Customer', 'type' => 'text'],
            ['key' => 'items', 'bn' => 'আইটেম', 'en' => 'Items', 'type' => 'text'],
            ['key' => 'subtotal', 'bn' => 'সাবটোটাল', 'en' => 'Subtotal', 'type' => 'money', 'sort' => 'sales.subtotal'],
            ['key' => 'discount', 'bn' => 'ডিসকাউন্ট', 'en' => 'Discount', 'type' => 'money', 'sort' => 'sales.discount'],
            ['key' => 'vat', 'bn' => 'ভ্যাট', 'en' => 'VAT', 'type' => 'money', 'sort' => 'sales.vat'],
            ['key' => 'total', 'bn' => 'মোট', 'en' => 'Total', 'type' => 'money', 'sort' => 'sales.total'],
            ['key' => 'paid', 'bn' => 'পরিশোধ', 'en' => 'Paid', 'type' => 'money'],
            ['key' => 'due', 'bn' => 'বাকি', 'en' => 'Due', 'type' => 'money'],
            ['key' => 'status', 'bn' => 'পেমেন্ট স্ট্যাটাস', 'en' => 'Payment status', 'type' => 'badge'],
            ['key' => 'cashier', 'bn' => 'ক্যাশিয়ার', 'en' => 'Cashier', 'type' => 'text'],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return Sale::withoutGlobalScopes()
            ->whereIn('sales.shop_id', $shopIds)
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->leftJoin('users', 'users.id', '=', 'sales.user_id')
            ->leftJoin('table_orders', 'table_orders.id', '=', 'sales.table_order_id')
            ->leftJoin('shops', 'shops.id', '=', 'sales.shop_id')
            ->select('sales.*', 'customers.name as customer_name', 'users.name as cashier_name', 'table_orders.order_source as order_source', 'shops.name as branch_name')
            ->selectRaw(self::PAID.' as paid_amt');
    }

    public function searchable(): array
    {
        return ['sales.invoice_no', 'customers.name', 'customers.phone', 'users.name'];
    }

    public function search(Builder $q, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $q->where(function ($w) use ($like) {
            foreach ($this->searchable() as $c) {
                $w->orWhereRaw("{$c} LIKE ?", [$like]);
            }
            // a dish name finds the bills that sold it
            $w->orWhereRaw('exists (select 1 from sale_items si where si.sale_id = sales.id and si.product_name LIKE ?)', [$like]);
        });
    }

    public function dateColumn(): ?string
    {
        return 'sales.date';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        return [
            ['key' => 'order_type', 'bn' => 'অর্ডারের ধরন', 'en' => 'Order type', 'options' => [
                ['value' => 'dine_in', 'bn' => 'ডাইন-ইন/কাউন্টার', 'en' => 'Dine-in / counter'], ['value' => 'takeaway', 'bn' => 'টেকঅ্যাওয়ে', 'en' => 'Takeaway'],
                ['value' => 'delivery', 'bn' => 'ডেলিভারি', 'en' => 'Delivery'], ['value' => 'online', 'bn' => 'অনলাইন', 'en' => 'Online'],
            ]],
            ['key' => 'payment', 'bn' => 'পেমেন্ট স্ট্যাটাস', 'en' => 'Payment status', 'options' => [
                ['value' => 'paid', 'bn' => 'পরিশোধিত', 'en' => 'Paid'], ['value' => 'due', 'bn' => 'বাকি/পেন্ডিং', 'en' => 'Due / pending'], ['value' => 'voided', 'bn' => 'বাতিল', 'en' => 'Voided'],
            ]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'order_type') {
            match ($value) {
                'online' => $q->where('sales.sale_type', 'online'),
                'dine_in' => $q->where(fn ($w) => $w->where('sales.sale_type', '<>', 'online')->orWhereNull('sales.sale_type'))
                    ->where(fn ($w) => $w->where('table_orders.order_source', 'dine_in')->orWhereNull('table_orders.order_source')),
                'takeaway', 'delivery' => $q->where('table_orders.order_source', $value),
                default => null,
            };
        } elseif ($key === 'payment') {
            match ($value) {
                'voided' => $q->whereNotNull('sales.voided_at'),
                'paid' => $q->whereNull('sales.voided_at')->where('sales.counted_in_reports', 1)->whereRaw(self::PAID.' >= sales.total - 0.01'),
                'due' => $q->whereNull('sales.voided_at')->whereRaw(self::PAID.' < sales.total - 0.01'),
                default => null,
            };
        }
    }

    public function defaultSort(): array
    {
        return ['date', 'desc'];
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $items = SaleItem::withoutGlobalScopes()->whereIn('sale_id', $records->pluck('id'))->orderBy('id')->get()->groupBy('sale_id');
        $types = ['online' => 'অনলাইন', 'takeaway' => 'টেকঅ্যাওয়ে', 'delivery' => 'ডেলিভারি', 'dine_in' => 'ডাইন-ইন/কাউন্টার'];

        return $records->map(function ($s) use ($items, $types) {
            $lines = $items->get($s->id, collect());
            $names = $lines->pluck('product_name')->map(fn ($n) => $n)->all();
            $itemText = implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ' +'.(count($names) - 3) : '');
            $paid = (float) $s->paid_amt;
            $voided = $s->voided_at !== null;
            $pending = ! $voided && ! $s->counted_in_reports;
            $due = ($voided ? 0.0 : max(0.0, (float) $s->total - $paid));
            $status = match (true) {
                $voided => ['v' => 'বাতিল', 'badge' => 'red'],
                $pending => ['v' => 'পেন্ডিং', 'badge' => 'amber'],
                $due <= 0.01 => ['v' => 'পরিশোধিত', 'badge' => 'green'],
                $paid > 0.01 => ['v' => 'আংশিক', 'badge' => 'amber'],
                default => ['v' => 'বাকি', 'badge' => 'red'],
            };
            $type = $s->sale_type === 'online' ? 'online' : ($s->order_source ?: 'dine_in');

            return [
                '_id' => $s->id,
                'invoice' => $s->invoice_no,
                'date' => substr((string) $s->date, 0, 10).' '.substr((string) $s->time, 0, 5),
                'order_type' => $types[$type] ?? $type,
                'customer' => $s->customer_name ?: 'ওয়াক-ইন',
                'items' => $itemText,
                'subtotal' => (float) $s->subtotal,
                'discount' => (float) $s->discount,
                'vat' => (float) $s->vat,
                'total' => (float) $s->total,
                'paid' => $voided ? 0.0 : $paid,
                'due' => $due,
                'status' => $status,
                'cashier' => $s->cashier_name ?: '—',
                'branch' => $s->branch_name,
                '_details' => $lines->map(fn ($l) => ['name' => $l->product_name, 'qty' => (float) $l->qty, 'price' => (float) $l->price, 'total' => round((float) $l->qty * (float) $l->price - (float) $l->discount, 2)])->values()->all(),
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $live = self::LIVE;
        $t = $this->aggregate($filtered, [
            "sum(case when {$live} then 1 else 0 end) as n",
            "sum(case when {$live} then sales.subtotal else 0 end) as subtotal",
            "sum(case when {$live} then sales.discount else 0 end) as discount",
            "sum(case when {$live} then sales.vat else 0 end) as vat",
            "sum(case when {$live} then sales.total else 0 end) as total",
            'sum(case when '.$live.' then '.self::PAID.' else 0 end) as paid',
            'sum(case when '.$live.' and '.self::PAID.' < sales.total - 0.01 then sales.total - '.self::PAID.' else 0 end) as due',
        ]);

        return [
            'invoice' => (int) ($t->n ?? 0).' বিল', 'subtotal' => (float) ($t->subtotal ?? 0), 'discount' => (float) ($t->discount ?? 0), 'vat' => (float) ($t->vat ?? 0),
            'total' => (float) ($t->total ?? 0), 'paid' => (float) ($t->paid ?? 0), 'due' => (float) ($t->due ?? 0),
        ];
    }
}
