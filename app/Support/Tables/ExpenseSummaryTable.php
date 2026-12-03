<?php

namespace App\Support\Tables;

use App\Models\Expense;
use App\Models\SalaryPayment;
use Illuminate\Http\Request;

/**
 * Expenses by category for a period — how many, how much, how it was paid and each category's share. The total is exactly the
 * "total expenses" line of the Profit & Loss for the same period (it is the same Expense rows).
 */
class ExpenseSummaryTable extends StatementTable
{
    public function key(): string
    {
        return 'expense-summary';
    }

    public function title(): array
    {
        return ['bn' => 'খরচের সারসংক্ষেপ (ক্যাটাগরি অনুযায়ী)', 'en' => 'Expense summary by category'];
    }

    public function description(): array
    {
        return ['bn' => 'ভাড়া, বেতন, বিদ্যুৎ … কোন খাতে কত খরচ, ক্যাশ না ব্যাংকে, কত শতাংশ', 'en' => 'Rent, salary, utilities … how much per category, cash or bank, and the share'];
    }

    public function group(): string
    {
        return 'accounts';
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
            ['key' => 'category', 'bn' => 'ক্যাটাগরি', 'en' => 'Category', 'type' => 'text'],
            ['key' => 'count', 'bn' => 'কতবার', 'en' => 'Entries', 'type' => 'number'],
            ['key' => 'amount', 'bn' => 'মোট খরচ', 'en' => 'Total', 'type' => 'money'],
            ['key' => 'share', 'bn' => 'শতাংশ', 'en' => 'Share', 'type' => 'percent'],
            ['key' => 'cash', 'bn' => 'ক্যাশ থেকে', 'en' => 'Paid by cash', 'type' => 'money'],
            ['key' => 'bank', 'bn' => 'ব্যাংক থেকে', 'en' => 'Paid by bank', 'type' => 'money'],
            ['key' => 'avg', 'bn' => 'গড়', 'en' => 'Average', 'type' => 'money', 'hidden' => true],
        ];
    }

    public function showsDateFilter(): bool
    {
        return true;
    }

    /** nothing chosen = this month so far */
    public function range(Request $request): array
    {
        return [$request->query('from') ?: now()->startOfMonth()->toDateString(), $request->query('to') ?: now()->toDateString()];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);

        $groups = Expense::withoutGlobalScopes()->whereIn('expenses.shop_id', $shopIds)
            ->whereDate('expenses.date', '>=', $from)->whereDate('expenses.date', '<=', $to)
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->groupBy('expense_categories.name')
            ->selectRaw("expense_categories.name as category, COUNT(*) as n, SUM(expenses.amount) as amount, SUM(CASE WHEN expenses.method = 'bank' THEN expenses.amount ELSE 0 END) as bank, SUM(CASE WHEN expenses.method = 'bank' THEN 0 ELSE expenses.amount END) as cash")
            ->get();

        // salaries paid through the HR screen are an expense of the period too (owner decision 2026-12-03): a line of their own, so the total
        // stays the "total expenses" of the Profit & Loss. The cash / bank columns hold what left the drawer or the bank when the salary was
        // paid; the part taken back from an earlier advance left it back then.
        $pay = SalaryPayment::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->whereDate('paid_date', '>=', $from)->whereDate('paid_date', '<=', $to)
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(net_paid + advance_deduction), 0) as amount, COALESCE(SUM(CASE WHEN method = 'cash' THEN net_paid ELSE 0 END), 0) as cash, COALESCE(SUM(CASE WHEN method <> 'cash' THEN net_paid ELSE 0 END), 0) as bank")->first();
        if ($pay && (int) $pay->n > 0) {
            $groups->push((object) ['category' => 'কর্মচারীর বেতন (HR payroll)', 'n' => $pay->n, 'amount' => $pay->amount, 'cash' => $pay->cash, 'bank' => $pay->bank]);
        }

        $total = (float) $groups->sum('amount');
        $rows = $groups->map(fn ($g) => [
            'category' => $g->category ?: 'অন্যান্য / Uncategorised',
            'count' => (int) $g->n, 'amount' => round((float) $g->amount, 2), 'share' => $this->pct((float) $g->amount, $total),
            'cash' => round((float) $g->cash, 2), 'bank' => round((float) $g->bank, 2), 'avg' => $g->n ? round((float) $g->amount / $g->n, 2) : 0.0,
        ])->sortByDesc('amount')->values()->all();
        if ($pay && (int) $pay->n > 0) {
            $rows[] = ['_kind' => 'head', 'category' => ['bn' => 'বেতনের লাইনে ক্যাশ/ব্যাংক ঘরে শুধু বেতন দেওয়ার দিন যা বেরিয়েছে; আগে দেওয়া অগ্রিম থেকে কাটা অংশ তখনই বেরিয়েছিল।', 'en' => 'On the salary line the cash / bank columns hold what left on the day salary was paid; the part taken back from an earlier advance left back then.']];
        }

        return ['rows' => $rows, 'summary' => [
            'category' => count($rows).' টি ক্যাটাগরি', 'count' => (int) $groups->sum('n'), 'amount' => round($total, 2), 'share' => $total > 0 ? 100.0 : 0.0,
            'cash' => round((float) $groups->sum('cash'), 2), 'bank' => round((float) $groups->sum('bank'), 2),
            'avg' => $groups->sum('n') ? round($total / $groups->sum('n'), 2) : 0.0,
        ]];
    }
}
