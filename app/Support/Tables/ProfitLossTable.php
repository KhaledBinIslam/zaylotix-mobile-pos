<?php

namespace App\Support\Tables;

use App\Models\Expense;
use App\Support\Reports;
use Illuminate\Http\Request;

/**
 * Profit & Loss for a period, one branch or all of them. It is NOT a second profit calculation: every headline figure comes from
 * Reports::combinedRangeStats() — the very function the Reports page and the Daily Khata are built on — and the expense lines are
 * the same Expense rows, only grouped by category, so the lines always add up to the figure the owner already knows.
 *
 *   net sales        = gross sales − refunds given back
 *   gross profit     = net sales − cost of goods sold (cost of what was sold, less the cost of what came back)
 *   net profit       = gross profit − every expense − damage / wastage
 */
class ProfitLossTable extends StatementTable
{
    public function key(): string
    {
        return 'profit-loss';
    }

    public function title(): array
    {
        return ['bn' => 'লাভ-ক্ষতির হিসাব (P&L)', 'en' => 'Profit & Loss'];
    }

    public function description(): array
    {
        return ['bn' => 'নিট বিক্রি, খাবারের খরচ, মোট মুনাফা, খরচ ক্যাটাগরি অনুযায়ী এবং নিট মুনাফা', 'en' => 'Net sales, food cost, gross profit, expenses by category and net profit'];
    }

    public function note(): array
    {
        return [
            'bn' => 'ক্যাশে বাতিল করা বিল ধরা হয়নি। রিপোর্ট পেজ ও দৈনিক খাতার সাথে এই হিসাব একই — শুধু ক্যাটাগরি ধরে সাজানো।',
            'en' => 'Voided bills are not counted. Same figures as the Reports page and the Daily Khata, laid out by category.',
        ];
    }

    public function group(): string
    {
        return 'accounts';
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
            ['key' => 'line', 'bn' => 'বিবরণ', 'en' => 'Line', 'type' => 'text'],
            ['key' => 'amount', 'bn' => 'টাকা', 'en' => 'Amount', 'type' => 'money'],
            ['key' => 'pct', 'bn' => 'নিট বিক্রির %', 'en' => '% of net sales', 'type' => 'percent'],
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
        $r = Reports::combinedRangeStats($shopIds, $from, $to);
        $net = (float) $r['salesAmt'];
        $p = fn (float $v) => $this->pct($v, $net);

        $categories = Expense::withoutGlobalScopes()->whereIn('expenses.shop_id', $shopIds)
            ->whereDate('expenses.date', '>=', $from)->whereDate('expenses.date', '<=', $to)
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->groupBy('expense_categories.name')
            ->selectRaw('expense_categories.name as category, SUM(expenses.amount) as amount')
            ->get()
            ->map(fn ($c) => ['category' => $c->category ?: 'অন্যান্য / Uncategorised', 'amount' => round((float) $c->amount, 2)])
            ->sortByDesc('amount')->values();

        $L = fn (string $bn, string $en) => ['bn' => $bn, 'en' => $en];
        $saleProfitOnly = Reports::saleProfitOnly($shopIds);
        $netRow = ['_kind' => 'total', 'line' => $L('নিট মুনাফা (Net profit)', 'Net profit'), 'amount' => round($r['net'], 2), 'pct' => $p($r['net'])];
        $rows = [
            ['_kind' => 'head', 'line' => $L('আয়', 'Revenue')],
            ['_indent' => 1, 'line' => $L('মোট বিক্রি', 'Gross sales'), 'amount' => round($r['grossSales'], 2), 'pct' => $p($r['grossSales'])],
            ['_indent' => 1, 'line' => $L('বাদ: বিক্রি ফেরত / রিফান্ড', 'Less: sales returns / refunds'), 'amount' => round($r['returnsTotal'], 2), 'pct' => $p($r['returnsTotal'])],
            ['_kind' => 'sub', 'line' => $L('নিট বিক্রি', 'Net sales'), 'amount' => round($net, 2), 'pct' => $net > 0 ? 100.0 : 0.0],

            ['_kind' => 'head', 'line' => $L('বিক্রীত পণ্য / খাবারের খরচ', 'Cost of goods sold')],
            ['_indent' => 1, 'line' => $L('বাদ: খাবার ও পণ্যের খরচ (COGS)', 'Less: food & goods cost (COGS)'), 'amount' => round($r['cogs'], 2), 'pct' => $p($r['cogs'])],
            ['_kind' => 'sub', 'line' => $L('মোট মুনাফা (Gross profit)', 'Gross profit'), 'amount' => round($r['grossProfit'], 2), 'pct' => $p($r['grossProfit'])],

        ];
        if ($saleProfitOnly) {
            $rows[] = $netRow;
        }
        $rows[] = ['_kind' => 'head', 'line' => $saleProfitOnly ? $L('খরচ — আলাদা হিসাব, নিট লাভ থেকে কাটা হয়নি', 'Expenses — counted separately, not taken off net profit') : $L('পরিচালন খরচ', 'Operating expenses')];
        foreach ($categories as $c) {
            $rows[] = ['_indent' => 1, 'line' => $c['category'], 'amount' => $c['amount'], 'pct' => $p($c['amount'])];
        }
        // salaries paid through the HR screen are an expense of the period too (owner decision 2026-12-03) — their own line, so the lines add up to the total
        if ($r['payroll'] > 0) {
            $rows[] = ['_indent' => 1, 'line' => $L('কর্মচারীর বেতন (HR payroll)', 'Salaries paid through HR payroll'), 'amount' => round($r['payroll'], 2), 'pct' => $p($r['payroll'])];
        }
        if ($categories->isEmpty() && $r['payroll'] <= 0) {
            $rows[] = ['_indent' => 1, 'line' => $L('এই সময়ে কোনো খরচ নেই', 'No expenses in this period'), 'amount' => 0.0, 'pct' => 0.0];
        }
        $rows[] = ['_kind' => 'sub', 'line' => $L('মোট খরচ', 'Total expenses'), 'amount' => round($r['exp'], 2), 'pct' => $p($r['exp'])];
        // losses: products damaged or expired, and (owner decision 2026-12-02) the ingredients a restaurant threw away — both reduce profit
        $rows[] = ['_kind' => 'head', 'line' => $L('ক্ষতি ও নষ্ট', 'Losses')];
        $rows[] = ['_indent' => 1, 'line' => $L('নষ্ট / মেয়াদোত্তীর্ণ পণ্য', 'Damaged / expired products'), 'amount' => round($r['dmg'] - $r['wasteIngredients'], 2), 'pct' => $p($r['dmg'] - $r['wasteIngredients'])];
        $rows[] = ['_indent' => 1, 'line' => $L('নষ্ট হওয়া কাঁচামাল (উপাদান)', 'Ingredient wastage'), 'amount' => round($r['wasteIngredients'], 2), 'pct' => $p($r['wasteIngredients'])];
        $rows[] = ['_kind' => 'sub', 'line' => $L('মোট নষ্ট / ক্ষতি (Damage & wastage)', 'Damage & wastage'), 'amount' => round($r['dmg'], 2), 'pct' => $p($r['dmg'])];
        if (! $saleProfitOnly) {
            $rows[] = $netRow;
        }

        return ['rows' => $rows];
    }
}
