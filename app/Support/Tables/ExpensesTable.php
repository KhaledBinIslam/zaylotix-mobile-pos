<?php

namespace App\Support\Tables;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Every expense — rent, salary, utilities, marketing … — with its category, amount and how it was paid. */
class ExpensesTable extends TableDefinition
{
    public function key(): string
    {
        return 'expenses';
    }

    public function title(): array
    {
        return ['bn' => 'খরচের তালিকা', 'en' => 'Expenses'];
    }

    public function description(): array
    {
        return ['bn' => 'ভাড়া, বেতন, বিদ্যুৎ, গ্যাস, বিজ্ঞাপন — সব খরচ ক্যাটাগরিসহ', 'en' => 'Every expense by category, amount and payment method'];
    }

    public function group(): string
    {
        return 'purchase';
    }

    public function permission(): ?string
    {
        return 'expenses';
    }

    public function feature(): ?string
    {
        return 'expenses';
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'expenses.date'],
            ['key' => 'ref', 'bn' => 'খরচ আইডি', 'en' => 'Expense ID', 'type' => 'text', 'sort' => 'expenses.id'],
            ['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'type' => 'text', 'sort' => 'expense_categories.name'],
            ['key' => 'memo', 'bn' => 'বিবরণ', 'en' => 'Description', 'type' => 'text'],
            ['key' => 'amount', 'bn' => 'পরিমাণ', 'en' => 'Amount', 'type' => 'money', 'sort' => 'expenses.amount'],
            ['key' => 'method', 'bn' => 'পেমেন্ট মাধ্যম', 'en' => 'Payment method', 'type' => 'badge', 'sort' => 'expenses.method'],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return Expense::withoutGlobalScopes()->whereIn('expenses.shop_id', $shopIds)
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->leftJoin('shops', 'shops.id', '=', 'expenses.shop_id')
            ->select('expenses.*', 'expense_categories.name as category_name', 'shops.name as branch_name');
    }

    public function searchable(): array
    {
        return ['expenses.memo', 'expense_categories.name', 'expense_categories.name_en'];
    }

    public function dateColumn(): ?string
    {
        return 'expenses.date';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        $cats = ExpenseCategory::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['name'])->pluck('name')->unique()->values();

        return [
            ['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'options' => $cats->map(fn ($n) => ['value' => $n, 'bn' => $n, 'en' => $n])->all()],
            ['key' => 'method', 'bn' => 'পেমেন্ট মাধ্যম', 'en' => 'Payment method', 'options' => [['value' => 'cash', 'bn' => 'ক্যাশ', 'en' => 'Cash'], ['value' => 'bank', 'bn' => 'ব্যাংক', 'en' => 'Bank']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'category') {
            $q->where('expense_categories.name', $value);
        } elseif ($key === 'method') {
            $q->where('expenses.method', $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(fn ($e) => [
            '_id' => $e->id,
            'date' => substr((string) $e->date, 0, 10),
            'ref' => 'EXP-'.$e->id,
            'category' => $e->category_name ?: '—',
            'memo' => $e->memo ?: '—',
            'amount' => (float) $e->amount,
            'method' => ['v' => $e->method === 'bank' ? 'ব্যাংক' : 'ক্যাশ', 'badge' => $e->method === 'bank' ? 'blue' : 'gray'],
            'branch' => $e->branch_name,
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(expenses.amount), 0) as total']);

        return ['date' => (int) $t->n.' টি', 'amount' => (float) $t->total];
    }
}
