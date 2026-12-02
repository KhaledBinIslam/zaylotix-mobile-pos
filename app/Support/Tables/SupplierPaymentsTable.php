<?php

namespace App\Support\Tables;

use App\Models\Supplier;
use App\Models\SupplierPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Every payment made to a supplier: when, how much, how it was paid and what the supplier's balance was before and after. */
class SupplierPaymentsTable extends TableDefinition
{
    public function key(): string
    {
        return 'supplier-payments';
    }

    public function title(): array
    {
        return ['bn' => 'সাপ্লায়ারকে পরিশোধ', 'en' => 'Supplier payments'];
    }

    public function description(): array
    {
        return ['bn' => 'কাকে কবে কত টাকা দেওয়া হয়েছে, ক্যাশ না ব্যাংকে, আগে ও পরে কত বাকি', 'en' => 'Who was paid how much and when, by which method, and the balance before and after'];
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
        return 'suppliers';
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'supplier_payments.date'],
            ['key' => 'ref', 'bn' => 'পেমেন্ট আইডি', 'en' => 'Payment ID', 'type' => 'text', 'sort' => 'supplier_payments.id'],
            ['key' => 'supplier', 'bn' => 'সাপ্লায়ার', 'en' => 'Supplier', 'type' => 'text', 'sort' => 'suppliers.name'],
            ['key' => 'amount', 'bn' => 'পরিমাণ', 'en' => 'Amount', 'type' => 'money', 'sort' => 'supplier_payments.amount'],
            ['key' => 'method', 'bn' => 'মাধ্যম', 'en' => 'Method', 'type' => 'badge', 'sort' => 'supplier_payments.method'],
            ['key' => 'before', 'bn' => 'আগে বাকি', 'en' => 'Owed before', 'type' => 'money', 'sort' => 'supplier_payments.payable_before'],
            ['key' => 'after', 'bn' => 'পরে বাকি', 'en' => 'Owed after', 'type' => 'money', 'sort' => 'supplier_payments.payable_after'],
            ['key' => 'user', 'bn' => 'কে দিয়েছে', 'en' => 'Paid by', 'type' => 'text', 'hidden' => true],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return SupplierPayment::withoutGlobalScopes()->whereIn('supplier_payments.shop_id', $shopIds)
            ->leftJoin('suppliers', 'suppliers.id', '=', 'supplier_payments.supplier_id')
            ->leftJoin('users', 'users.id', '=', 'supplier_payments.user_id')
            ->leftJoin('shops', 'shops.id', '=', 'supplier_payments.shop_id')
            ->select('supplier_payments.*', 'suppliers.name as supplier_name', 'users.name as user_name', 'shops.name as branch_name');
    }

    public function searchable(): array
    {
        return ['suppliers.name', 'supplier_payments.method'];
    }

    public function dateColumn(): ?string
    {
        return 'supplier_payments.date';
    }

    public function defaultDays(): ?int
    {
        return 90;
    }

    public function filters(array $shopIds): array
    {
        $suppliers = Supplier::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);

        return [
            ['key' => 'supplier', 'bn' => 'সাপ্লায়ার', 'en' => 'Supplier', 'options' => $suppliers->map(fn ($s) => ['value' => (string) $s->id, 'bn' => $s->name, 'en' => $s->name])->all()],
            ['key' => 'method', 'bn' => 'মাধ্যম', 'en' => 'Method', 'options' => [['value' => 'cash', 'bn' => 'ক্যাশ', 'en' => 'Cash'], ['value' => 'bank', 'bn' => 'ব্যাংক / মোবাইল', 'en' => 'Bank / mobile']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'supplier') {
            $q->where('supplier_payments.supplier_id', (int) $value);
        } elseif ($key === 'method') {
            $value === 'cash' ? $q->where('supplier_payments.method', 'cash') : $q->where('supplier_payments.method', '!=', 'cash');
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(fn ($p) => [
            '_id' => $p->id, 'date' => substr((string) $p->date, 0, 10), 'ref' => 'SP-'.$p->id, 'supplier' => $p->supplier_name ?: '—',
            'amount' => (float) $p->amount,
            'method' => ['v' => $p->method === 'cash' ? 'ক্যাশ' : ucfirst((string) $p->method), 'badge' => $p->method === 'cash' ? 'gray' : 'blue'],
            'before' => $p->payable_before !== null ? (float) $p->payable_before : null,
            'after' => $p->payable_after !== null ? (float) $p->payable_after : null,
            'user' => $p->user_name, 'branch' => $p->branch_name,
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(supplier_payments.amount), 0) as total']);

        return ['date' => (int) $t->n.' টি', 'amount' => round((float) $t->total, 2)];
    }
}
