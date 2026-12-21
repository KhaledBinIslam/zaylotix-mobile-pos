<?php

namespace App\Support;

use App\Models\Damage;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\IngredientWaste;
use App\Models\Payment;
use App\Models\PreparationItem;
use App\Models\SalaryPayment;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRating;
use App\Models\SalesReturn;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\Customer;
use App\Models\User;

class Reports
{
    /**
     * What payroll cost the business between two dates (by the day it was paid, like an expense): what was paid out PLUS the part taken
     * back from a salary advance — the advance itself was cash handed out earlier and was never an expense, so the salary is the cost the
     * day it is settled. Owner decision 2026-12-03: salaries paid through the HR screen reduce net profit everywhere the profit is shown
     * (until then they took money out of the drawer but no profit figure felt them).
     *
     * @param  array<int>|null  $shopIds  null = the current shop (tenant scope); a list = exactly those shops
     */
    public static function payrollCost(?array $shopIds, string $from, string $to): float
    {
        $q = $shopIds === null ? SalaryPayment::query() : SalaryPayment::withoutGlobalScopes()->whereIn('shop_id', $shopIds);

        return (float) $q->whereDate('paid_date', '>=', $from)->whereDate('paid_date', '<=', $to)->sum(\Illuminate\Support\Facades\DB::raw('net_paid + advance_deduction'));
    }

    /**
     * Cash the owner or a partner took out of the till between two dates — the "তোলা" (withdrawn) figure of the Daily Khata.
     * Exactly the money that left the CASH drawer for the owner's own use, read straight from the records that moved it:
     *  - a cash withdrawal written in the cash ledger (cash_transactions, type withdraw), and
     *  - a partner's withdrawal paid from cash (partner_transactions, type withdrawal, method cash).
     * Not counted, because they are something else: an expense, a supplier or salary payment, a cash→bank transfer, and a partner's
     * withdrawal paid from the bank.
     *
     * @param  array<int>  $shopIds  exactly these shops (the tenant scope is bypassed on purpose — an owner may look at all branches)
     * @return array{total: float, by_day: array<string,float>, entries: list<array<string,mixed>>} entries = the newest $entryLimit, newest first
     */
    public static function cashTaken(array $shopIds, string $from, string $to, int $entryLimit = 30): array
    {
        $manual = \Illuminate\Support\Facades\DB::table('cash_transactions as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->whereIn('t.shop_id', $shopIds)->where('t.type', 'withdraw')
            ->whereDate('t.date', '>=', $from)->whereDate('t.date', '<=', $to)
            ->get(['t.id', 't.shop_id', 't.date', 't.amount', 't.note', 't.to_label', 'u.name as by_name'])
            ->map(fn ($r) => ['date' => substr((string) $r->date, 0, 10), 'amount' => round((float) $r->amount, 2), 'by' => $r->by_name, 'note' => $r->note ?: $r->to_label,
                'partner' => false, 'shop_id' => (int) $r->shop_id, 'sort' => 'a'.str_pad((string) $r->id, 12, '0', STR_PAD_LEFT)]);
        $partners = \Illuminate\Support\Facades\DB::table('partner_transactions as t')->join('partners as p', 'p.id', '=', 't.partner_id')
            ->whereIn('t.shop_id', $shopIds)->where('t.type', 'withdrawal')->where('t.method', 'cash')
            ->whereDate('t.date', '>=', $from)->whereDate('t.date', '<=', $to)
            ->get(['t.id', 't.shop_id', 't.date', 't.amount', 't.note', 'p.name as by_name'])
            ->map(fn ($r) => ['date' => substr((string) $r->date, 0, 10), 'amount' => round((float) $r->amount, 2), 'by' => $r->by_name, 'note' => $r->note,
                'partner' => true, 'shop_id' => (int) $r->shop_id, 'sort' => 'b'.str_pad((string) $r->id, 12, '0', STR_PAD_LEFT)]);

        $all = $manual->concat($partners);
        $byDay = $all->groupBy('date')->map(fn ($rows) => round((float) $rows->sum('amount'), 2))->all();

        return [
            'total' => round((float) $all->sum('amount'), 2),
            'by_day' => $byDay,
            // newest day first; inside a day the later entry first (a made-up sort key keeps manual and partner rows in a stable order)
            'entries' => $all->sortByDesc(fn ($e) => $e['date'].$e['sort'])->take($entryLimit)->values()->map(fn ($e) => collect($e)->except('sort')->all())->all(),
        ];
    }

    public static function rangeStats(string $from, string $to): array
    {
        $inRange = fn ($query) => $query->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        // SQL-aggregated (see docs/SCALING_GUIDE.md item #6) — every figure
        // below was already a plain SUM()/COUNT() over the range, just
        // computed in PHP after fetching every row; MySQL's SUM() already
        // skips NULL (e.g. an old return row with no `cost` recorded) the
        // exact same way the old `$r->cost === null ? 0.0 : ...` guard did,
        // and `sale_type` is a NOT NULL column with a DB default, so there
        // is no row this could ever treat differently than before. Nothing
        // here reads an actual Sale/SalesReturn row anymore, only sums.
        $saleQuery = $inRange(Sale::query());

        // Gross sales includes an exchange's own replacement-item Sale
        // (sale_type='exchange') — it's a real sale of real goods, it's only
        // excluded from the *bill count*/visits/loyalty below ($countedSales),
        // never from revenue or profit.
        $grossSales = (float) (clone $saleQuery)->sum('total');
        $totalCostIssued = $grossSales - (float) (clone $saleQuery)->sum('profit');

        $countedSalesQuery = (clone $saleQuery)->where('sale_type', '!=', 'exchange');

        [$returnsTotal, $costRecovered] = self::returnTotals($inRange(SalesReturn::query()->onLiveBills()));

        // Net sales = gross sales minus whatever was actually handed back
        // (a plain refund or the "give back" half of an exchange) — a
        // returned sale's original revenue was never really kept, so this
        // is shown net rather than leaving the headline figure inflated by
        // money that went back out.
        $salesAmt = $grossSales - $returnsTotal;
        // Cost of a returned item comes back out of COGS the moment it's
        // credited back, whether it was resalable (back on the shelf) or
        // damaged (written off) — either way that cost was already expensed
        // once as part of the original sale. A damaged return's actual
        // loss still shows up correctly below via its own Damage entry (see
        // ReturnController::process) hitting $dmg; recovering its cost here
        // too is what keeps that from being a double subtraction rather than
        // creating one — the same cost figure feeds both places by
        // construction. Old return rows (saved before the `cost` column
        // existed) contribute 0 here, so their full refund stays subtracted
        // from net sales with nothing recovered — same as this report has
        // always treated them.
        $cogs = $totalCostIssued - $costRecovered;
        $grossProfit = $salesAmt - $cogs;

        // expenses = the Expense rows plus payroll paid through the HR screen (owner decision 2026-12-03); `payroll` is also returned on its
        // own so a breakdown can show it as a line of its own
        $payroll = self::payrollCost(null, $from, $to);
        $exp = (float) $inRange(Expense::query())->sum('amount') + $payroll;
        // damage / wastage = damaged or expired PRODUCTS plus the INGREDIENTS a restaurant threw away (owner decision 2026-12-02:
        // ingredient wastage reduces net profit, the way other restaurant systems treat it)
        $wasteIngredients = (float) $inRange(IngredientWaste::query())->sum('loss');
        $dmg = (float) $inRange(Damage::query())->sum('loss') + $wasteIngredients;

        // Sum each sale's own stored `vat` (set at checkout time from the
        // shop's VAT mode/rate *then*), never re-derive it from the range
        // total using the shop's *current* settings — a shop that later
        // switches vat_mode or turnover_rate would otherwise see every past
        // report/export silently recalculate under the new rule and stop
        // matching what was actually charged on those invoices.
        $vat = (float) (clone $countedSalesQuery)->sum('vat');

        $net = self::saleProfitOnly(null) ? $grossProfit : $grossProfit - $exp - $dmg;

        return compact('grossSales', 'returnsTotal', 'salesAmt', 'cogs', 'grossProfit', 'exp', 'payroll', 'dmg', 'wasteIngredients', 'vat', 'net') + [
            'count' => (clone $countedSalesQuery)->count(),
        ];
    }

    /**
     * Feature `khata_sale_profit`: this owner reads "net profit" as what the sales earned, so expense and damage are shown on their own and never
     * taken off it. Decided here, once, so the Reports page, the Daily Khata, the tables, the exports and the nightly summary cannot disagree.
     * For several shops it applies only when every one of them has the switch.
     *
     * @param  array<int>|null  $shopIds  null = the current shop
     */
    public static function saleProfitOnly(?array $shopIds): bool
    {
        $current = \App\Support\Tenancy::shop();
        if ($shopIds === null || ($current && array_map('intval', array_values($shopIds)) === [(int) $current->id])) {
            return (bool) $current?->hasFeature('khata_sale_profit');
        }
        $shops = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->get();

        return $shops->isNotEmpty() && $shops->every(fn ($s) => $s->hasFeature('khata_sale_profit'));
    }

    /**
     * [total refund given, total cost recovered (known-cost rows only)] for
     * a SalesReturn query in range — the two building blocks rangeStats()/
     * combinedRangeStats() need to show returns as their own line without
     * double-counting a damaged return's cost against its own Damage entry.
     * Takes the query itself (not `->get()`'d rows) so both sums run as
     * plain SQL SUM() — MySQL already skips a NULL `cost` row exactly like
     * the old `$r->cost === null ? 0.0 : $r->cost` guard did by hand.
     */
    private static function returnTotals($returnsQuery): array
    {
        $returnsTotal = (float) (clone $returnsQuery)->sum('refund');
        $costRecovered = (float) (clone $returnsQuery)->sum('cost');

        return [$returnsTotal, $costRecovered];
    }

    /**
     * Daily khata: one row per calendar day (newest first) for one or several shops — bills, sales, returns, gross profit,
     * expense, damage and net profit, each day computed with exactly the rule rangeStats() uses for a whole range, so the
     * rows ALWAYS add up to rangeStats()/combinedRangeStats() over the same range (a test proves it). Voided bills and
     * returns of voided bills count nowhere (D13/D14). Days with no activity are included so the table has no gaps.
     *
     * @param  array<int>  $shopIds
     * @return array{rows: array<int,array<string,mixed>>, totals: array<string,mixed>}
     */
    public static function dailyKhata(array $shopIds, string $from, string $to): array
    {
        $scope = fn ($q) => $q->withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        $sales = $scope(Sale::query())->live()
            ->selectRaw("DATE(date) as d, SUM(total) as total, SUM(profit) as profit, SUM(CASE WHEN sale_type != 'exchange' THEN 1 ELSE 0 END) as cnt")
            ->groupBy('d')->get()->keyBy('d');
        $returns = $scope(SalesReturn::query()->onLiveBills())
            ->selectRaw('DATE(date) as d, SUM(refund) as refund, SUM(cost) as cost')->groupBy('d')->get()->keyBy('d');
        $expenses = $scope(Expense::query())->selectRaw('DATE(date) as d, SUM(amount) as amt')->groupBy('d')->pluck('amt', 'd');
        $damages = $scope(Damage::query())->selectRaw('DATE(date) as d, SUM(loss) as amt')->groupBy('d')->pluck('amt', 'd');
        $ingredientWaste = $scope(IngredientWaste::query())->selectRaw('DATE(date) as d, SUM(loss) as amt')->groupBy('d')->pluck('amt', 'd');
        // payroll is paid on a day like an expense (by paid_date), so the expense column of a day carries it
        $payrollByDay = SalaryPayment::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->whereDate('paid_date', '>=', $from)->whereDate('paid_date', '<=', $to)
            ->selectRaw('DATE(paid_date) as d, SUM(net_paid + advance_deduction) as amt')->groupBy('d')->pluck('amt', 'd');

        $saleProfitOnly = self::saleProfitOnly($shopIds);
        $rows = [];
        $totals = ['count' => 0, 'gross_sales' => 0.0, 'returns' => 0.0, 'sales' => 0.0, 'gross_profit' => 0.0, 'expense' => 0.0, 'damage' => 0.0, 'net' => 0.0];
        $end = \Carbon\Carbon::parse($from)->startOfDay();
        for ($d = \Carbon\Carbon::parse($to)->startOfDay(); $d->gte($end); $d = $d->copy()->subDay()) {
            $k = $d->toDateString();
            $s = $sales->get($k);
            $r = $returns->get($k);
            $gross = (float) ($s->total ?? 0);
            $issuedCost = $gross - (float) ($s->profit ?? 0);
            $ret = (float) ($r->refund ?? 0);
            $netSales = $gross - $ret;
            $gp = $netSales - ($issuedCost - (float) ($r->cost ?? 0));
            $exp = (float) ($expenses[$k] ?? 0) + (float) ($payrollByDay[$k] ?? 0);
            $dmg = (float) ($damages[$k] ?? 0) + (float) ($ingredientWaste[$k] ?? 0);
            $row = [
                'date' => $k, 'count' => (int) ($s->cnt ?? 0), 'gross_sales' => round($gross, 2), 'returns' => round($ret, 2),
                'sales' => round($netSales, 2), 'gross_profit' => round($gp, 2), 'expense' => round($exp, 2),
                'damage' => round($dmg, 2), 'net' => round($saleProfitOnly ? $gp : $gp - $exp - $dmg, 2),
            ];
            $rows[] = $row;
            foreach ($totals as $key => $_) {
                $totals[$key] += $row[$key];
            }
        }
        foreach ($totals as $key => $v) {
            $totals[$key] = round($v, 2);
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Same shape as rangeStats(), but across every shop_id in a multi-branch
     * business at once -- explicitly bypasses the tenant scope (Sale/Expense/
     * Damage/SalesReturn are all normally scoped to just Tenancy::id(), one
     * shop) since this is the one place summing across shops is intentional.
     * Also breaks the total down per branch so an owner can compare them.
     */
    public static function combinedRangeStats(array $shopIds, string $from, string $to): array
    {
        $inRange = fn ($query) => $query->withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        // SQL-aggregated — same reasoning as rangeStats() above, including
        // $byBranch below, which is now one GROUP BY shop_id query instead
        // of fetching every sale row just to re-group it in PHP.
        $saleQuery = $inRange(Sale::query())->live();

        $grossSales = (float) (clone $saleQuery)->sum('total');
        $totalCostIssued = $grossSales - (float) (clone $saleQuery)->sum('profit');

        $countedSalesQuery = (clone $saleQuery)->where('sale_type', '!=', 'exchange');

        [$returnsTotal, $costRecovered] = self::returnTotals($inRange(SalesReturn::query()->onLiveBills()));

        $salesAmt = $grossSales - $returnsTotal;
        $cogs = $totalCostIssued - $costRecovered;
        $grossProfit = $salesAmt - $cogs;

        $payroll = self::payrollCost($shopIds, $from, $to);
        $exp = (float) $inRange(Expense::query())->sum('amount') + $payroll;
        $wasteIngredients = (float) $inRange(IngredientWaste::query())->sum('loss');
        $dmg = (float) $inRange(Damage::query())->sum('loss') + $wasteIngredients;
        $vat = (float) (clone $countedSalesQuery)->sum('vat');
        $net = self::saleProfitOnly($shopIds) ? $grossProfit : $grossProfit - $exp - $dmg;

        $shopNames = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->pluck('name', 'id');
        $byBranchRows = (clone $saleQuery)
            ->selectRaw('shop_id, COUNT(*) as cnt, SUM(total) as total_sum, SUM(profit) as profit_sum')
            ->groupBy('shop_id')
            ->get();
        $byBranch = $byBranchRows->map(fn ($r) => [
            'shop_name' => $shopNames->get($r->shop_id, '—'),
            'count' => (int) $r->cnt,
            'total' => round((float) $r->total_sum, 2),
            'profit' => round((float) $r->profit_sum, 2),
        ])->sortByDesc('total')->values()->all();

        return compact('grossSales', 'returnsTotal', 'salesAmt', 'cogs', 'grossProfit', 'exp', 'payroll', 'dmg', 'wasteIngredients', 'vat', 'net', 'byBranch') + [
            'count' => (clone $countedSalesQuery)->count(),
        ];
    }

    /**
     * Company Dashboard (multi-branch "Business Dashboard" view, Khaled's
     * explicit ask): one row per branch in the business group — sales/
     * profit for the given range (reusing combinedRangeStats's byBranch
     * shape, but keyed by shop_id here so it can be merged with the
     * point-in-time figures below), plus stock value, expenses (same
     * range), customer due, supplier payable, employee count, and
     * low-stock/out-of-stock counts. Every figure uses the same formula
     * already used elsewhere (stock value: ExportController::stockRows(),
     * due/payable: ReportController's summary, low-stock: Product's own
     * scopes) — nothing reinvented, just broken out per shop_id instead
     * of summed company-wide.
     *
     * @param  array<int>  $shopIds
     * @return array<int, array{shop_id:int, shop_name:string, sales_total:float, sales_count:int, profit:float, stock_value:float, expenses_total:float, customer_due:float, supplier_payable:float, employee_count:int, low_stock_count:int, out_of_stock_count:int}>
     */
    public static function companyBranchBreakdown(array $shopIds, string $from, string $to): array
    {
        $shops = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->get(['id', 'name']);

        $salesByBranch = Sale::withoutGlobalScopes()->live()->whereIn('shop_id', $shopIds)
            ->where('sale_type', '!=', 'exchange')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw('shop_id, COUNT(*) as cnt, SUM(total) as total_sum, SUM(profit) as profit_sum')
            ->groupBy('shop_id')->get()->keyBy('shop_id');

        $expenseByBranch = Expense::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw('shop_id, SUM(amount) as total')->groupBy('shop_id')->get()->keyBy('shop_id');

        // payroll paid through the HR screen is an expense of the branch too (see payrollCost)
        $payrollByBranch = SalaryPayment::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->whereDate('paid_date', '>=', $from)->whereDate('paid_date', '<=', $to)
            ->selectRaw('shop_id, SUM(net_paid + advance_deduction) as total')->groupBy('shop_id')->pluck('total', 'shop_id');

        $dueByBranch = Customer::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->selectRaw('shop_id, SUM(due) as total')->groupBy('shop_id')->get()->keyBy('shop_id');

        $payableByBranch = Supplier::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->selectRaw('shop_id, SUM(payable) as total')->groupBy('shop_id')->get()->keyBy('shop_id');

        $employeeByBranch = Employee::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->where('status', 'active')
            ->selectRaw('shop_id, COUNT(*) as cnt')->groupBy('shop_id')->get()->keyBy('shop_id');

        $lowStockByBranch = Product::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->lowStock()->selectRaw('shop_id, COUNT(*) as cnt')->groupBy('shop_id')->get()->keyBy('shop_id');

        $outOfStockByBranch = Product::withoutGlobalScopes()->whereIn('shop_id', $shopIds)
            ->outOfStock()->selectRaw('shop_id, COUNT(*) as cnt')->groupBy('shop_id')->get()->keyBy('shop_id');

        return $shops->map(fn (Shop $s) => [
            'shop_id' => $s->id,
            'shop_name' => $s->name,
            'sales_total' => round((float) ($salesByBranch->get($s->id)->total_sum ?? 0), 2),
            'sales_count' => (int) ($salesByBranch->get($s->id)->cnt ?? 0),
            'profit' => round((float) ($salesByBranch->get($s->id)->profit_sum ?? 0), 2),
            // D7: each branch's own stock figure, valued by the same rule as the Accounts card (lots at their own cost)
            'stock_value' => round(StockValuation::total($s->id), 2),
            'expenses_total' => round((float) ($expenseByBranch->get($s->id)->total ?? 0) + (float) ($payrollByBranch[$s->id] ?? 0), 2),
            'customer_due' => round((float) ($dueByBranch->get($s->id)->total ?? 0), 2),
            'supplier_payable' => round((float) ($payableByBranch->get($s->id)->total ?? 0), 2),
            'employee_count' => (int) ($employeeByBranch->get($s->id)->cnt ?? 0),
            'low_stock_count' => (int) ($lowStockByBranch->get($s->id)->cnt ?? 0),
            'out_of_stock_count' => (int) ($outOfStockByBranch->get($s->id)->cnt ?? 0),
        ])->sortByDesc('sales_total')->values()->all();
    }

    /**
     * The head-office view's extra columns per branch (kept apart from companyBranchBreakdown so that list and its export stay exactly as they were):
     * gross = what the items sold would have fetched at their list price, discount = every line discount plus the bill's own discount, returns = money
     * refunded for goods brought back in the range, net = gross - discount - returns. Attendance: today's marks per branch, plus the range's present/absent/leave days.
     * Exchange bills are left out, like everywhere else on that dashboard.
     *
     * @return array<int, array<string, float|int>> keyed by shop id
     */
    public static function companyBranchExtras(array $shopIds, string $from, string $to): array
    {
        $items = SaleItem::withoutGlobalScopes()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereIn('sales.shop_id', $shopIds)->whereNull('sales.voided_at')->where('sales.counted_in_reports', true)->where('sales.sale_type', '!=', 'exchange')
            ->whereDate('sales.date', '>=', $from)->whereDate('sales.date', '<=', $to)
            ->selectRaw('sales.shop_id as shop_id, SUM(sale_items.price * sale_items.qty) as gross, SUM(sale_items.discount) as line_discount')
            ->groupBy('sales.shop_id')->get()->keyBy('shop_id');

        $billDiscount = Sale::withoutGlobalScopes()->live()->whereIn('shop_id', $shopIds)->where('sale_type', '!=', 'exchange')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw('shop_id, SUM(discount) as d')->groupBy('shop_id')->pluck('d', 'shop_id');

        $returns = SalesReturn::withoutGlobalScopes()->onLiveBills()->whereIn('shop_id', $shopIds)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw('shop_id, SUM(refund) as r')->groupBy('shop_id')->pluck('r', 'shop_id');

        $staff = Employee::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->where('status', 'active')->pluck('id', 'id');
        $empShop = Employee::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->where('status', 'active')->pluck('shop_id', 'id');
        $today = now()->toDateString();
        $marks = \App\Models\Attendance::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->whereIn('employee_id', $staff->all())
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['shop_id', 'employee_id', 'date', 'status']);

        $out = [];
        foreach ($shopIds as $id) {
            $gross = (float) ($items->get($id)->gross ?? 0);
            $discount = (float) ($items->get($id)->line_discount ?? 0) + (float) ($billDiscount[$id] ?? 0);
            $ret = (float) ($returns[$id] ?? 0);
            $mine = $marks->where('shop_id', $id);
            $todayMarks = $mine->filter(fn ($m) => $m->date->toDateString() === $today);
            $employees = $empShop->filter(fn ($s) => (int) $s === (int) $id)->count();
            $out[$id] = [
                'gross_sales' => round($gross, 2),
                'discount_total' => round($discount, 2),
                'returns_total' => round($ret, 2),
                'net_sales' => round($gross - $discount - $ret, 2),
                'att_employees' => $employees,
                'att_today_present' => $todayMarks->whereIn('status', ['present', 'half_day'])->count(),
                'att_today_absent' => $todayMarks->where('status', 'absent')->count(),
                'att_today_leave' => $todayMarks->where('status', 'leave')->count(),
                'att_range_present' => $mine->where('status', 'present')->count() + 0.5 * $mine->where('status', 'half_day')->count(),
                'att_range_absent' => $mine->where('status', 'absent')->count(),
                'att_range_leave' => $mine->where('status', 'leave')->count(),
            ];
        }

        return $out;
    }

    /**
     * Per-product performance for the range — qty sold, revenue, and profit
     * — grouped by the sale_items.product_name *snapshot*, not the live
     * product_id, so a since-renamed or since-deleted product still shows
     * up correctly under the name it was actually sold under. Ordered by
     * qty sold, so this doubles as both the "top-selling items" and
     * "item-wise profit margin" report Khaled asked for — the same table
     * answers both.
     */
    /**
     * Per-cashier cash-drawer reconciliation: how much cash each staff
     * member (or the owner, if they also work the counter) personally rang
     * up/collected/refunded during the range — so it can be checked against
     * what's actually handed over at shift-end. Deliberately limited to
     * sales, due-collections, and refunds — the everyday counter actions —
     * not purchases/expenses, which are normally an owner/back-office
     * decision rather than something attributable to a specific cashier's
     * drawer.
     */
    public static function cashierCashBreakdown(string $from, string $to): array
    {
        $inRange = fn ($query) => $query->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        $cashSalesByUser = $inRange(Sale::query())
            ->with('payments')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($sales) => (float) $sales->sum(fn ($s) => $s->payments->where('method', 'cash')->sum('amount')));

        $cashDueByUser = $inRange(Payment::where('method', 'cash'))
            ->get()
            ->groupBy('user_id')
            ->map(fn ($payments) => (float) $payments->sum('amount'));

        $cashReturnsByUser = $inRange(SalesReturn::query()->onLiveBills())
            ->get()
            ->groupBy('user_id')
            // D2/D11: only the part that really left the CASH DRAWER — a bKash refund came off the bank balance and a
            // credit bill's due share was never cash. Rows written before the legs existed keep their whole refund.
            ->map(fn ($returns) => (float) $returns->sum(fn ($r) => $r->refund_cash !== null ? (float) $r->refund_cash : (float) $r->refund));

        $userIds = $cashSalesByUser->keys()
            ->merge($cashDueByUser->keys())
            ->merge($cashReturnsByUser->keys())
            ->filter() // drop the null bucket — no attributable user
            ->unique();

        $users = User::whereIn('id', $userIds)->get(['id', 'name', 'role'])->keyBy('id');

        return $userIds->map(function ($uid) use ($cashSalesByUser, $cashDueByUser, $cashReturnsByUser, $users) {
            $sales = $cashSalesByUser[$uid] ?? 0.0;
            $due = $cashDueByUser[$uid] ?? 0.0;
            $returns = $cashReturnsByUser[$uid] ?? 0.0;

            return [
                'user_id' => $uid,
                'name' => $users[$uid]->name ?? '—',
                'role' => $users[$uid]->role ?? null,
                'cash_sales' => round($sales, 2),
                'cash_due_collected' => round($due, 2),
                'cash_returns' => round($returns, 2),
                'expected_cash' => round($sales + $due - $returns, 2),
            ];
        })->sortByDesc('expected_cash')->values()->all();
    }

    public static function topProducts(string $from, string $to, int $limit = 20)
    {
        return self::productStats($from, $to)->sortByDesc('qty_sold')->take($limit)->values();
    }

    /** The mirror of topProducts — slowest-moving items in the range, so an owner can spot dead stock instead of only ever seeing what's selling well. Only ever includes a product that sold at least once in the range; a product with zero sales isn't "slow", it's simply unsold, and belongs on the stock/low-stock views instead. */
    public static function bottomProducts(string $from, string $to, int $limit = 20)
    {
        return self::productStats($from, $to)->sortBy('qty_sold')->take($limit)->values();
    }

    /** Per-product profit/margin — Khaled's explicit request: topProducts()/
     *  bottomProducts() already compute revenue and profit per product, but
     *  only to rank by quantity sold (for "what's moving" / "what's dead
     *  stock"), capped at 20 either way. This is the same underlying
     *  numbers, ranked by profit instead, uncapped up to a generous 200 (a
     *  shop with more distinct products sold in one range than that is
     *  itself a rare edge case, not worth an extra paginated screen for),
     *  so an owner can see which products are actually worth stocking. */
    public static function productProfitReport(string $from, string $to)
    {
        return self::productStats($from, $to)->sortByDesc('profit')->take(200)->values()->map(function ($row) {
            $revenue = (float) $row->revenue;
            $row->margin_pct = $revenue > 0 ? round(((float) $row->profit / $revenue) * 100, 1) : 0;

            return $row;
        });
    }

    /**
     * The shared base for topProducts/bottomProducts/productProfitReport —
     * per-product qty/revenue/profit from sale_items, with every
     * invoice-linked return (sale_item_id set — the old no-receipt flow has
     * no sale_item to attribute a name from) in the same range netted out.
     * Without this, a fully-refunded sale still showed as "sold" here even
     * though Reports::rangeStats()'s own P&L had already zeroed it out —
     * this keeps sum(profit) across every row here identical to
     * rangeStats()'s $grossProfit for the same range (same identity:
     * grossProfit = sum(sale profit) − returnImpact(all returns), just
     * distributed per product instead of summed once).
     */
    private static function productStats(string $from, string $to): \Illuminate\Support\Collection
    {
        $rows = SaleItem::whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->selectRaw('product_name, SUM(qty) as qty_sold, SUM(qty * price - discount) as revenue, SUM((price - cost) * qty - discount) as profit')
            ->groupBy('product_name')
            ->get()
            ->keyBy('product_name');

        $returns = SalesReturn::onLiveBills()->whereNotNull('sale_item_id')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('saleItem:id,product_name')
            ->get()
            ->filter(fn (SalesReturn $r) => $r->saleItem !== null)
            ->groupBy(fn (SalesReturn $r) => $r->saleItem->product_name);

        foreach ($returns as $productName => $group) {
            $qtyImpact = (float) $group->sum('qty');
            $revenueImpact = (float) $group->sum('refund');
            $profitImpact = (float) $group->sum(fn (SalesReturn $r) => $r->cost === null ? (float) $r->refund : (float) $r->refund - (float) $r->cost);

            if (! $rows->has($productName)) {
                // the original sale fell outside this range (e.g. returned
                // today against last week's sale) — still has to show up,
                // negative, or the product-sum-vs-P&L identity above breaks
                $rows->put($productName, (object) ['product_name' => $productName, 'qty_sold' => 0, 'revenue' => 0, 'profit' => 0]);
            }

            $row = $rows->get($productName);
            $row->qty_sold = (float) $row->qty_sold - $qtyImpact;
            $row->revenue = round((float) $row->revenue - $revenueImpact, 2);
            $row->profit = round((float) $row->profit - $profitImpact, 2);
        }

        return $rows->values();
    }

    /** Retail vs wholesale split — how much of the range's revenue/profit came from each sale_type (see the wholesale_pricing migration). */
    public static function salesByType(string $from, string $to): array
    {
        $sales = Sale::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get();

        return $sales->groupBy(fn (Sale $s) => $s->sale_type ?? 'retail')
            ->map(fn ($group) => [
                'count' => $group->count(),
                'total' => round((float) $group->sum('total'), 2),
                'profit' => round((float) $group->sum('profit'), 2),
            ])->all();
    }

    /**
     * What came INTO stock over the period, in taka, serial by serial —
     * Khaled: "koto tk er mal utche ... kon serial e koto tk er maal
     * utche ... details e report paowa jai". Read straight off the
     * stock_intakes ledger (App\Support\IntakeLedger writes it inside the
     * same transaction as every stock movement), so this figure cannot
     * drift from what actually happened. The ledger starts the day it
     * shipped — goods taken in before that predate it and are not
     * reconstructed, because a reconstruction is exactly the kind of
     * guess that shows a wrong amount.
     *
     * @return array{total_cost: float, total_qty: float, products: array}
     */
    public static function intakeReport(string $from, string $to): array
    {
        /*
         * Business-wide, not per-shop: Baby Park's stock is one pool
         * across both branches ("2 shop e stock ektai"), so goods taken
         * in at either branch belong in the same answer to "কত টাকার মাল
         * উঠেছে". No double counting is possible — IntakeLedger writes
         * only at the controller that physically received the goods,
         * never from CatalogSync's branch copies.
         */
        $shopIds = Tenancy::businessShopIds(Tenancy::id());

        $rows = \App\Models\StockIntake::withoutGlobalScopes()
            ->whereIn('shop_id', $shopIds)
            ->with(['product' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name', 'name_en'),
                'variant' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'size', 'color'),
                'supplier' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
                'user:id,name'])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->orderByDesc('id')
            ->get();

        // grouped by the article's NAME (its serial), not product_id — the
        // same article is a different row at the main shop and the branch
        // (CatalogSync copies), and L-90000 taken in at both must be one
        // line, not two
        $products = $rows->groupBy(fn ($r) => $r->product?->name ?? ('#'.$r->product_id))->map(fn ($group) => [
            'name' => $group->first()->product?->name ?? '—',
            'qty' => (float) $group->sum('qty'),
            'total_cost' => round((float) $group->sum('total_cost'), 2),
            'entries' => $group->map(fn ($r) => [
                'date' => $r->created_at->format('d/m/Y h:i A'),
                'variant' => trim(implode(' ', array_filter([$r->variant?->size, $r->variant?->color]))) ?: null,
                'qty' => (float) $r->qty,
                'unit_cost' => (float) $r->unit_cost,
                'total_cost' => (float) $r->total_cost,
                'supplier' => $r->supplier?->name,
                'by' => $r->user?->name,
            ])->values()->all(),
        ])->sortByDesc('total_cost')->values()->all();

        return [
            'total_cost' => round((float) $rows->sum('total_cost'), 2),
            'total_qty' => (float) $rows->sum('qty'),
            'products' => $products,
            // from WHOM, totalled — month-end questions come per supplier
            // ("Jubilee theke e mashe koto taka-r mal"); "Nil" is the row
            // for intakes recorded without one
            'suppliers' => $rows->groupBy(fn ($r) => $r->supplier?->name ?? 'Nil')->map(fn ($g, $name) => [
                'name' => $name,
                'qty' => (float) $g->sum('qty'),
                'total_cost' => round((float) $g->sum('total_cost'), 2),
            ])->sortByDesc('total_cost')->values()->all(),
        ];
    }

    /**
     * Sales by brand (feature: brands — SEAMAN Phase 4). The brand a sale
     * answers to is the VARIANT's where set, else the product's — the
     * helmet rule. Grouped in PHP off one eager-loaded pass over the
     * period's sale items; "Nil" collects everything unbranded.
     */
    public static function brandReport(string $from, string $to): array
    {
        // same line math productStats() uses, so a brand's totals always
        // reconcile with the product report over the same range
        $items = SaleItem::query()
            ->whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->with([
                'product' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'brand_id'),
                'variant' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'brand_id'),
                // Part 1 — the EXACT lot this sale actually depleted knows
                // its own brand most precisely of all (a helmet sold from
                // the 'Lotus' lot is a Lotus sale even if the variant/
                // product itself carries no single brand) — null for any
                // sale that predates the feature or wasn't lot-resolved
                'source' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'brand_id'),
            ])
            ->get(['id', 'sale_id', 'product_id', 'product_variant_id', 'product_source_id', 'qty', 'price', 'discount', 'cost']);

        $brandNames = \App\Models\Brand::pluck('name', 'id');

        return $items->groupBy(function ($item) use ($brandNames) {
            $brandId = $item->source?->brand_id ?? $item->variant?->brand_id ?? $item->product?->brand_id;

            return $brandId ? ($brandNames[$brandId] ?? 'Nil') : 'Nil';
        })->map(fn ($g, $name) => [
            'brand' => $name,
            'qty' => (float) $g->sum('qty'),
            'revenue' => round((float) $g->sum(fn ($i) => $i->qty * $i->price - $i->discount), 2),
            'profit' => round((float) $g->sum(fn ($i) => ($i->price - $i->cost) * $i->qty - $i->discount), 2),
        ])->sortByDesc('revenue')->values()->all();
    }

    /** Item-wise purchase totals — the purchase-side mirror of topProducts, since Khaled asked for "কী কিনলাম" to be as visible as "কী বিক্রি করলাম". Only purchases that actually named a product (a money-only purchase, e.g. paying a utility bill, has no product_id and is excluded). */
    public static function itemWisePurchases(string $from, string $to, int $limit = 50)
    {
        return Purchase::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->whereNotNull('product_id')
            ->with('product:id,name,emoji')
            ->get()
            ->groupBy('product_id')
            ->map(fn ($group) => [
                'product_name' => $group->first()->product?->name ?? $group->first()->supplier ?? 'অজানা',
                'qty' => (float) $group->sum('qty'),
                'amount' => round((float) $group->sum('amount'), 2),
            ])
            ->sortByDesc('amount')
            ->take($limit)
            ->values();
    }

    /**
     * Per-batch picture: what's left, what sold in this range, and which
     * supplier it came from — the batch-tracking counterpart to
     * itemWisePurchases(), read straight off the allocation records
     * BatchStock::deduct() already stamps onto each sale_item rather than
     * a second sold-qty ledger that could drift out of sync. Lists every
     * batch that's either still on hand or moved something in this range —
     * a long-empty batch from months ago doesn't clutter the list forever.
     */
    public static function batchWiseReport(string $from, string $to, int $limit = 100)
    {
        $soldByBatch = SaleItem::whereNotNull('batch_allocations')
            ->whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->get(['batch_allocations'])
            ->flatMap(fn (SaleItem $i) => $i->batch_allocations ?? [])
            ->groupBy('batch_id')
            ->map(fn ($group) => (float) $group->sum('qty'));

        return ProductBatch::with(['product:id,name,emoji', 'supplier:id,name'])
            ->where(fn ($q) => $q->where('qty', '>', 0)->orWhereIn('id', $soldByBatch->keys()))
            ->orderBy('expiry_date')
            ->limit($limit)
            ->get()
            ->map(fn (ProductBatch $b) => [
                'id' => $b->id,
                'product_name' => $b->product?->name ?? 'অজানা',
                'batch_no' => $b->batch_no,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'supplier_name' => $b->supplier?->name,
                'qty_remaining' => (float) $b->qty,
                'qty_sold' => (float) ($soldByBatch[$b->id] ?? 0),
                'cost' => round((float) $b->cost, 2),
            ])
            ->values();
    }

    /**
     * Restaurant-only breakdown: how much came from dine-in vs takeaway vs
     * each named 3rd-party delivery platform, and (separately) how much
     * each named waiter personally rang up — both read off `table_order_id`
     * (every restaurant-origin sale carries one, split bill or not), never
     * duplicated onto the sale itself.
     */
    public static function restaurantBreakdown(string $from, string $to): array
    {
        $sales = Sale::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->whereNotNull('table_order_id')
            ->with('tableOrder')
            ->get();

        $bySource = $sales->groupBy(function (Sale $s) {
            $order = $s->tableOrder;
            if (! $order) {
                return 'অজানা';
            }

            return match ($order->order_source) {
                'delivery' => $order->delivery_platform ?: 'ডেলিভারি (নাম নেই)',
                'takeaway' => 'টেকঅ্যাওয়ে',
                default => 'ডাইন-ইন',
            };
        })->map(fn ($group) => ['count' => $group->count(), 'total' => round((float) $group->sum('total'), 2)])
            ->sortByDesc('total')
            ->all();

        $byWaiter = $sales->filter(fn (Sale $s) => filled($s->tableOrder?->waiter_name))
            ->groupBy(fn (Sale $s) => $s->tableOrder->waiter_name)
            ->map(fn ($group) => ['count' => $group->count(), 'total' => round((float) $group->sum('total'), 2)])
            ->sortByDesc('total')
            ->all();

        return ['by_source' => $bySource, 'by_waiter' => $byWaiter];
    }

    /**
     * Revenue/cost/profit/qty per product category over the range — a line
     * item with no category (or a since-deleted product) falls into a
     * single "uncategorized" bucket rather than being silently dropped.
     * Cost/profit added on top of the original qty/revenue-only version —
     * same per-line profit formula productStats() uses ((price-cost)*qty -
     * discount), so sum(profit) here still reconciles to rangeStats().
     */
    public static function categoryReport(string $from, string $to): array
    {
        $byCategory = SaleItem::whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->with('product.category')
            ->get()
            ->groupBy(fn (SaleItem $i) => $i->product?->category?->name ?: 'অশ্রেণীবদ্ধ')
            ->map(fn ($group) => [
                'qty' => (float) $group->sum('qty'),
                'revenue' => (float) $group->sum(fn (SaleItem $i) => $i->qty * $i->price - $i->discount),
                'profit' => (float) $group->sum(fn (SaleItem $i) => ($i->price - $i->cost) * $i->qty - $i->discount),
            ]);

        // same reasoning as productStats() — a return's refund/qty/cost must
        // come back out of its category's total too, or a fully-refunded
        // sale keeps inflating that category after the P&L already zeroed
        // it out.
        $returnsByCategory = SalesReturn::onLiveBills()->whereNotNull('sale_item_id')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('saleItem.product.category')
            ->get()
            ->filter(fn (SalesReturn $r) => $r->saleItem !== null)
            ->groupBy(fn (SalesReturn $r) => $r->saleItem->product?->category?->name ?: 'অশ্রেণীবদ্ধ');

        foreach ($returnsByCategory as $category => $group) {
            $existing = $byCategory->get($category, ['qty' => 0, 'revenue' => 0, 'profit' => 0]);
            $profitImpact = (float) $group->sum(fn (SalesReturn $r) => $r->cost === null ? (float) $r->refund : (float) $r->refund - (float) $r->cost);
            $byCategory->put($category, [
                'qty' => $existing['qty'] - (float) $group->sum('qty'),
                'revenue' => round($existing['revenue'] - (float) $group->sum('refund'), 2),
                'profit' => round($existing['profit'] - $profitImpact, 2),
            ]);
        }

        return $byCategory->map(function ($row) {
            $row['margin_pct'] = $row['revenue'] > 0 ? round(($row['profit'] / $row['revenue']) * 100, 1) : 0;

            return $row;
        })->sortByDesc('revenue')->all();
    }

    /**
     * Read-only, rule-based view of the SAME invoices everyone else sees —
     * date range + an optional category + an optional invoice/customer
     * search — never a hand-picked subset of individual invoices (see
     * this session's conversation: a "pick which invoices count" feature
     * was explicitly refused as a revenue-concealment risk; this is its
     * safe replacement). Nothing here writes anything or changes which
     * invoices/stock/due exist — it only narrows which already-real
     * invoices this one count/sales/paid/due summary is computed over.
     *
     * Paid/due per invoice mirrors the exact same tendered/credit-sale
     * fallback ReturnController::tenderedFor() already uses, so this never
     * drifts from how due is computed everywhere else in the app.
     */
    public static function filteredInvoiceStats(string $from, string $to, ?int $categoryId = null, ?string $q = null): array
    {
        $sales = Sale::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->when($categoryId, fn ($query) => $query->whereHas('items.product', fn ($p) => $p->where('category_id', $categoryId)))
            ->when($q, fn ($query) => $query->where(fn ($qq) => $qq->where('invoice_no', 'like', '%'.$q.'%')
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%'.$q.'%')->orWhere('phone', 'like', '%'.$q.'%'))))
            ->with('payments')
            ->get(['id', 'total', 'payment_mode', 'customer_id']);

        $salesAmt = 0.0;
        $paid = 0.0;
        foreach ($sales as $sale) {
            $salesAmt += (float) $sale->total;
            $paid += $sale->payments->isEmpty()
                ? ($sale->payment_mode === 'credit' ? 0.0 : (float) $sale->total)
                : (float) $sale->payments->sum('amount');
        }

        return [
            'count' => $sales->count(),
            'sales_amt' => round($salesAmt, 2),
            'paid' => round($paid, 2),
            'due' => round(max(0, $salesAmt - $paid), 2),
        ];
    }

    /**
     * Profit attributed to whoever rang up the sale (Sale.user_id) — the
     * profit counterpart to cashierCashBreakdown()'s cash-drawer view.
     * Returns reduce the selling user's own profit (SalesReturn.user_id is
     * whoever processed the return, normally the same cashier handling the
     * counter that shift, same attribution cashierCashBreakdown() already
     * uses for cash returns).
     */
    public static function salespersonProfitReport(string $from, string $to): array
    {
        $inRange = fn ($query) => $query->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        $byUser = $inRange(Sale::query())->where('sale_type', '!=', 'exchange')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($group) => [
                'count' => $group->count(),
                'revenue' => (float) $group->sum('total'),
                'profit' => (float) $group->sum('profit'),
            ]);

        $returnsByUser = $inRange(SalesReturn::query()->onLiveBills())->get()->groupBy('user_id');
        foreach ($returnsByUser as $userId => $group) {
            if (! $userId) {
                continue;
            }
            $existing = $byUser->get($userId, ['count' => 0, 'revenue' => 0, 'profit' => 0]);
            $profitImpact = (float) $group->sum(fn (SalesReturn $r) => $r->cost === null ? (float) $r->refund : (float) $r->refund - (float) $r->cost);
            $byUser->put($userId, [
                'count' => $existing['count'],
                'revenue' => round($existing['revenue'] - (float) $group->sum('refund'), 2),
                'profit' => round($existing['profit'] - $profitImpact, 2),
            ]);
        }

        $users = User::whereIn('id', $byUser->keys()->filter())->get(['id', 'name', 'role'])->keyBy('id');

        return $byUser->map(function ($row, $userId) use ($users) {
            $row['user_id'] = $userId;
            $row['name'] = $users[$userId]->name ?? 'অজানা';
            $row['margin_pct'] = $row['revenue'] > 0 ? round(($row['profit'] / $row['revenue']) * 100, 1) : 0;

            return $row;
        })->sortByDesc('profit')->values()->all();
    }

    /**
     * Per-product profit broken down by branch — combinedRangeStats()'s
     * byBranch is already per-branch, but only as one aggregate total per
     * branch; this is the item-level cut across the same set of shops, for
     * a main shop comparing e.g. "which branch sells product X best".
     * Deliberately a separate method rather than folding into
     * combinedRangeStats() — that one feeds the always-shown summary card,
     * this one is a bigger, opt-in table.
     */
    public static function branchProductProfitReport(array $shopIds, string $from, string $to): array
    {
        $rows = self::branchSaleLines($shopIds, $from, $to, false);
        $shopNames = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'shop_id' => $r->shop_id,
            'shop_name' => $shopNames->get($r->shop_id, '—'),
            'product_name' => $r->product_name,
            'qty_sold' => (float) $r->qty_sold,
            'revenue' => round((float) $r->revenue, 2),
            'profit' => round((float) $r->profit, 2),
        ])->sortByDesc('profit')->values()->all();
    }

    /**
     * What the cross-branch product/variant reports are built from: the sale lines of every shop in $shopIds
     * in range, counted the way a single shop's own reports count them (productStats()).
     *
     * Found by driving the real app against a two-branch Baby Park, 2026-11-26: these two reports use
     * withoutGlobalScopes() to reach across shops, which also switched off Sale's 'active' scope — so a
     * VOIDED sale (and one flagged counted_in_reports = false) stayed in the branch's revenue and profit,
     * and a refunded piece never came out. The scope's two conditions are restored below, and invoice-linked
     * returns are netted against the SELLING branch (the line's own shop_id) — the product/size is what is
     * being compared, so a piece sold at branch 2 and taken back at the main shop reduces branch 2's line.
     * (The cash for that refund still leaves the till it was paid from; see rangeStats().)
     *
     * @return \Illuminate\Support\Collection<int, object{shop_id:int, product_name:string, variant_label:?string, qty_sold:float, revenue:float, profit:float}>
     */
    private static function branchSaleLines(array $shopIds, string $from, string $to, bool $byVariant): \Illuminate\Support\Collection
    {
        $query = SaleItem::withoutGlobalScopes()
            ->whereIn('shop_id', $shopIds)
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScopes()
                ->whereNull('voided_at')->where('counted_in_reports', true)
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to));

        $cols = $byVariant ? ['shop_id', 'product_name', 'variant_label'] : ['shop_id', 'product_name'];
        $key = fn ($shopId, $name, $label) => $shopId.'|'.$name.($byVariant ? '|'.$label : '');

        $rows = $query->whereNotNull($byVariant ? 'product_variant_id' : 'id')
            ->selectRaw(implode(', ', $cols).', SUM(qty) as qty_sold, SUM(qty * price - discount) as revenue, SUM((price - cost) * qty - discount) as profit')
            ->groupBy(...$cols)
            ->get()
            ->keyBy(fn ($r) => $key($r->shop_id, $r->product_name, $r->variant_label ?? null));

        $returns = SalesReturn::withoutGlobalScopes()->onLiveBills()
            ->whereNotNull('sale_item_id')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with(['saleItem' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'shop_id', 'product_name', 'variant_label', 'product_variant_id')])
            ->get()
            ->filter(fn (SalesReturn $r) => $r->saleItem !== null
                && in_array((int) $r->saleItem->shop_id, $shopIds, true)
                && (! $byVariant || $r->saleItem->product_variant_id !== null))
            ->groupBy(fn (SalesReturn $r) => $key($r->saleItem->shop_id, $r->saleItem->product_name, $r->saleItem->variant_label));

        foreach ($returns as $k => $group) {
            $first = $group->first()->saleItem;
            if (! $rows->has($k)) {
                // the sale itself fell outside the range (returned today against an older bill) — still shows, negative
                $rows->put($k, (object) ['shop_id' => $first->shop_id, 'product_name' => $first->product_name, 'variant_label' => $first->variant_label, 'qty_sold' => 0, 'revenue' => 0, 'profit' => 0]);
            }
            $row = $rows->get($k);
            $row->qty_sold = (float) $row->qty_sold - (float) $group->sum('qty');
            $row->revenue = round((float) $row->revenue - (float) $group->sum('refund'), 2);
            $row->profit = round((float) $row->profit - (float) $group->sum(fn (SalesReturn $r) => $r->cost === null ? (float) $r->refund : (float) $r->refund - (float) $r->cost), 2);
        }

        return $rows->values();
    }

    /**
     * Variant counterpart of branchProductProfitReport() — see
     * docs/BABY_PARK_PLAN.md. A shared-stock-pool chain's variant stock is
     * one combined number already (Product/ProductVariant::applyStockDelta()),
     * but Sale/SaleItem stays per-branch — so "which branch sold more of
     * size 40" can only be answered from SaleItem, grouped by both shop_id
     * and product_variant_id, the same cross-branch withoutGlobalScopes()
     * pattern branchProductProfitReport() already uses.
     */
    public static function branchVariantProfitReport(array $shopIds, string $from, string $to): array
    {
        $rows = self::branchSaleLines($shopIds, $from, $to, true);

        $shopNames = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'shop_id' => $r->shop_id,
            'shop_name' => $shopNames->get($r->shop_id, '—'),
            'product_name' => $r->product_name,
            'variant_label' => $r->variant_label,
            'qty_sold' => (float) $r->qty_sold,
            'revenue' => round((float) $r->revenue, 2),
            'profit' => round((float) $r->profit, 2),
        ])->sortByDesc('qty_sold')->values()->all();
    }

    /**
     * Per-IMEI/serial profit — a serial-tracked device is always qty=1 per
     * sale line, so this is just that line's own price/cost rather than an
     * aggregate. Excludes a line whose device was later returned (the
     * SalesReturn row already reverses that unit's sale via SaleReversal;
     * showing it here too would double it against rangeStats()).
     */
    public static function serialProfitReport(string $from, string $to, int $limit = 200)
    {
        $returnedItemIds = SalesReturn::whereNotNull('sale_item_id')
            ->whereHas('saleItem', fn ($q) => $q->whereNotNull('product_serial_id'))
            ->pluck('sale_item_id');

        return SaleItem::whereNotNull('product_serial_id')
            ->whereNotIn('id', $returnedItemIds)
            ->whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->with(['sale:id,invoice_no,date', 'serial:id,imei'])
            ->get()
            ->map(fn (SaleItem $i) => [
                'imei' => $i->serial?->imei ?? '—',
                'product_name' => $i->product_name,
                'invoice_no' => $i->sale?->invoice_no,
                'date' => $i->sale?->date?->toDateString(),
                'revenue' => round((float) $i->price - (float) $i->discount, 2),
                'cost' => round((float) $i->cost, 2),
                'profit' => round(((float) $i->price - (float) $i->cost) - (float) $i->discount, 2),
            ])
            ->sortByDesc('profit')
            ->take($limit)
            ->values();
    }

    /**
     * Per-variant profit (size/color), the profit counterpart to
     * variantInventoryBreakdown() — grouped by product_variant_id, not just
     * variant_label text, so two different products that happen to share a
     * label (e.g. both have a "42, কালো") never get merged into one row.
     */
    public static function variantProfitReport(string $from, string $to)
    {
        $rows = SaleItem::whereNotNull('product_variant_id')
            ->whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->selectRaw('product_variant_id, product_name, variant_label, SUM(qty) as qty_sold, SUM(qty * price - discount) as revenue, SUM((price - cost) * qty - discount) as profit')
            ->groupBy('product_variant_id', 'product_name', 'variant_label')
            ->get()
            ->keyBy('product_variant_id');

        $returns = SalesReturn::onLiveBills()->whereNotNull('product_variant_id')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->get()
            ->groupBy('product_variant_id');

        foreach ($returns as $variantId => $group) {
            if (! $rows->has($variantId)) {
                continue; // original sale fell outside this range — same as productStats(), rare enough to skip rather than reconstruct the row
            }
            $row = $rows->get($variantId);
            $profitImpact = (float) $group->sum(fn (SalesReturn $r) => $r->cost === null ? (float) $r->refund : (float) $r->refund - (float) $r->cost);
            $row->qty_sold = (float) $row->qty_sold - (float) $group->sum('qty');
            $row->revenue = round((float) $row->revenue - (float) $group->sum('refund'), 2);
            $row->profit = round((float) $row->profit - $profitImpact, 2);
        }

        return $rows->values()->sortByDesc('profit')->map(function ($row) {
            $revenue = (float) $row->revenue;
            $row->margin_pct = $revenue > 0 ? round(((float) $row->profit / $revenue) * 100, 1) : 0;

            return $row;
        })->values();
    }

    /**
     * A current stock snapshot (not date-ranged, unlike every report above —
     * "how much do I have right now", not "how much moved this week"),
     * broken down by category and by each color/size combination. Lets a
     * clothing shop answer "কোন category, color, size এ কতগুলো আছে" without
     * opening every product one at a time.
     */
    public static function variantInventoryBreakdown(): array
    {
        $rows = ProductVariant::with('product.category')
            ->get()
            ->map(fn (ProductVariant $v) => [
                'product_id' => $v->product_id,
                'product_name' => $v->product->name ?? '',
                'category' => $v->product?->category?->name ?: 'অশ্রেণীবদ্ধ',
                'color' => $v->color,
                'size' => $v->size,
                'stock' => $v->stock,
                // lets the frontend flag "this size is running low" — see
                // docs/BABY_PARK_PLAN.md. Branch-neutral on purpose: with
                // shared_stock_pool on, every pooled variant's stock is
                // already the one combined number (applyStockDelta()), so
                // this threshold check needs no branch dimension at all.
                'reorder_point' => $v->reorder_point,
            ]);

        $byCategory = $rows->groupBy('category')
            ->map(fn ($group, $category) => [
                'category' => $category,
                'total_stock' => (int) $group->sum('stock'),
                'variant_count' => $group->count(),
            ])
            ->sortByDesc('total_stock')
            ->values()
            ->all();

        return [
            'rows' => $rows->sortBy([['category', 'asc'], ['product_name', 'asc']])->values()->all(),
            'byCategory' => $byCategory,
        ];
    }

    /**
     * Total discount given away over the range, split into the overall
     * per-sale discount (Sale.discount) and the sum of every line's own
     * discount (SaleItem.discount) — the two are never double-counted
     * elsewhere in the app (an item discount reduces what a sale's own
     * `discount` field would otherwise need to cover), so they're reported
     * as two distinct figures rather than added together.
     */
    public static function discountReport(string $from, string $to): array
    {
        $inRange = fn ($query) => $query->whereDate('date', '>=', $from)->whereDate('date', '<=', $to);

        // a complimentary sale's discount = its full subtotal (see
        // PosController::performCheckout) — that's a gift, not merchandising
        // discount, and belongs in complimentaryReport() instead, not here
        $sales = $inRange(Sale::query())->where('is_complimentary', false)->get();
        $overallDiscount = (float) $sales->sum('discount');
        $itemDiscount = (float) SaleItem::whereIn('sale_id', $sales->pluck('id'))->sum('discount');

        return [
            'overall_discount' => round($overallDiscount, 2),
            'item_discount' => round($itemDiscount, 2),
            'total' => round($overallDiscount + $itemDiscount, 2),
            'sales_with_discount' => $sales->filter(fn (Sale $s) => (float) $s->discount > 0)->count(),
        ];
    }

    /** Free/staff-meal sales over the range — separate from discountReport() since these are gifts, not merchandising discounts. */
    public static function complimentaryReport(string $from, string $to): array
    {
        $sales = Sale::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->where('is_complimentary', true)
            ->with('user:id,name')
            ->orderByDesc('id')
            ->get();

        return [
            'count' => $sales->count(),
            'value_given_away' => round((float) $sales->sum('subtotal'), 2),
            'sales' => $sales->map(fn (Sale $s) => [
                'id' => $s->id, 'invoice_no' => $s->invoice_no, 'date' => $s->date->toDateString(),
                'subtotal' => (float) $s->subtotal, 'user_name' => $s->user?->name,
            ])->values(),
        ];
    }

    /**
     * Wastage over the range, grouped by product and reason — a view over the existing Damage entity — plus, for a restaurant, the
     * ingredients it threw away (grouped by ingredient and reason, marked as such), so the loss the profit already carries is listed.
     */
    public static function wastageReport(string $from, string $to, int $limit = 50)
    {
        $products = Damage::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('product:id,name,emoji')
            ->get()
            ->groupBy(fn (Damage $d) => $d->product_id.':'.$d->reason)
            ->map(fn ($group) => [
                'product_name' => $group->first()->product?->name ?? 'অজানা',
                'reason' => $group->first()->reason,
                'qty' => (float) $group->sum('qty'),
                'loss' => round((float) $group->sum('loss'), 2),
            ]);

        $ingredients = IngredientWaste::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get()
            ->groupBy(fn (IngredientWaste $w) => ($w->ingredient_id ?? $w->ingredient_name).':'.$w->reason)
            ->map(fn ($group) => [
                'product_name' => $group->first()->ingredient_name.' (উপাদান)',
                'reason' => IngredientWaste::reasonLabel($group->first()->reason),
                'qty' => (float) $group->sum('qty'),
                'loss' => round((float) $group->sum('loss'), 2),
            ]);

        return $products->concat($ingredients)->sortByDesc('loss')->take($limit)->values();
    }

    /** Average customer rating + the lowest-rated feedback in the range, from the public /rate/{sale} page. */
    public static function ratingReport(string $from, string $to): array
    {
        $ratings = SaleRating::whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->with('sale:id,invoice_no,date')
            ->get();

        return [
            'average' => $ratings->count() ? round($ratings->avg('stars'), 2) : null,
            'count' => $ratings->count(),
            'low' => $ratings->where('stars', '<=', 3)
                ->sortBy('stars')
                ->take(20)
                ->map(fn (SaleRating $r) => [
                    'invoice_no' => $r->sale?->invoice_no,
                    'stars' => $r->stars,
                    'comment' => $r->comment,
                    'date' => $r->sale?->date?->toDateString(),
                ])->values(),
        ];
    }

    /** Ingredient usage over the range, from recorded Preparation batches -- grouped by ingredient since the same one likely feeds several dishes. */
    public static function consumptionReport(string $from, string $to): array
    {
        return PreparationItem::whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->get()
            ->groupBy('ingredient_name')
            ->map(fn ($group, $name) => ['name' => $name, 'qty' => round((float) $group->sum('qty_consumed'), 3)])
            ->sortByDesc('qty')
            ->values()
            ->all();
    }

    /**
     * Sales volume by hour-of-day (0-23) × day-of-week (0=Sunday..6=Saturday)
     * over the range — a plain grid of counts, not a chart, since no
     * charting library exists in this project yet and one row of numbers
     * per weekday is enough to spot a shop's busy hours.
     */
    public static function heatmap(string $from, string $to): array
    {
        $sales = Sale::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['date', 'time', 'total']);

        // grid[dayOfWeek][hour] = ['count' => n, 'total' => sum]
        $grid = [];
        foreach (range(0, 6) as $d) {
            foreach (range(0, 23) as $h) {
                $grid[$d][$h] = ['count' => 0, 'total' => 0.0];
            }
        }

        foreach ($sales as $sale) {
            $dow = (int) \Carbon\Carbon::parse($sale->date)->dayOfWeek;
            $hour = (int) substr((string) $sale->time, 0, 2);
            $grid[$dow][$hour]['count']++;
            $grid[$dow][$hour]['total'] += (float) $sale->total;
        }

        return $grid;
    }

    /**
     * Gross profit split by sales channel — OFFLINE (the counter: POS, exchange, wholesale, restaurant…) versus
     * ONLINE (orders from the Online Business module, which only count once Delivered) — plus the total.
     *
     * Built on the very same figures rangeStats() uses, so offline + online ALWAYS equals rangeStats()'s
     * grossProfit for the range (a test pins that identity): each sale's own stored profit, less every refund's
     * (refund − cost) — a return is charged to the channel its ORIGINAL sale belonged to; a no-receipt return
     * belongs to the counter. Delivery charges and courier costs are not in this figure (they never were in the
     * P&L either); the Online Business profit report shows those, with ad spend and platform fees.
     *
     * @return array{offline: array<string,float|int>, online: array<string,float|int>, total: array<string,float|int>}
     */
    public static function profitByChannel(string $from, string $to): array
    {
        $blank = fn () => ['bills' => 0, 'sales' => 0.0, 'returns' => 0.0, 'net_sales' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'discount' => 0.0];
        $out = ['offline' => $blank(), 'online' => $blank()];

        $sales = Sale::query()
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw("CASE WHEN sale_type = 'online' THEN 'online' ELSE 'offline' END as channel, SUM(CASE WHEN sale_type <> 'exchange' THEN 1 ELSE 0 END) as bills, SUM(total) as sales, SUM(profit) as profit, SUM(discount) as discount")
            ->groupBy('channel')->get();
        foreach ($sales as $r) {
            $out[$r->channel]['bills'] = (int) $r->bills;
            $out[$r->channel]['sales'] = (float) $r->sales;
            $out[$r->channel]['profit'] = (float) $r->profit;
            $out[$r->channel]['discount'] = (float) $r->discount;
        }

        $returns = SalesReturn::onLiveBills()->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['id', 'sale_id', 'refund', 'cost']);
        // withoutGlobalScopes(): the original sale may sit at the SIBLING branch (a return taken at the other counter) —
        // the tenant scope would hide it and the return would be filed under the wrong channel. The ids come from this shop's own return rows.
        $types = $returns->isEmpty() ? collect() : Sale::withoutGlobalScopes()->whereIn('id', $returns->pluck('sale_id')->filter()->unique())->pluck('sale_type', 'id');
        foreach ($returns as $r) {
            $channel = ($r->sale_id && ($types[$r->sale_id] ?? null) === 'online') ? 'online' : 'offline';
            $out[$channel]['returns'] += (float) $r->refund;
            // a row saved before the cost column existed recovers nothing — same as rangeStats()
            $out[$channel]['profit'] -= (float) $r->refund - (float) ($r->cost ?? 0);
        }

        foreach (['offline', 'online'] as $c) {
            $out[$c]['net_sales'] = $out[$c]['sales'] - $out[$c]['returns'];
            $out[$c]['cost'] = $out[$c]['net_sales'] - $out[$c]['profit'];
            foreach (['sales', 'returns', 'net_sales', 'cost', 'profit', 'discount'] as $k) {
                $out[$c][$k] = round($out[$c][$k], 2);
            }
        }

        $total = $blank();
        foreach (['offline', 'online'] as $c) {
            foreach ($total as $k => $_) {
                $total[$k] += $out[$c][$k];
            }
        }
        $out['total'] = array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $total);

        return $out;
    }

    /**
     * Per-product profit with the offline / online split: one row per product, each channel's qty, revenue and
     * profit, and the total. Sale lines only carry their OWN discount, while a bill-level discount (POS manual
     * discount, coupon, redeemed points, an online order's overall discount) belongs to the bill — so
     * 'unallocated_discount' reports it per channel, and (sum of the product profits) − (that discount) is
     * exactly the channel profit profitByChannel() shows before returns.
     *
     * @return array{rows: array<int,array<string,mixed>>, unallocated_discount: array{offline: float, online: float, total: float}}
     */
    public static function productProfitByChannel(string $from, string $to, int $limit = 300): array
    {
        $isOnline = "CASE WHEN sales.sale_type = 'online' THEN 1 ELSE 0 END";
        $lines = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereNull('sales.voided_at')->where('sales.counted_in_reports', true)
            ->whereDate('sales.date', '>=', $from)->whereDate('sales.date', '<=', $to)
            ->selectRaw("sale_items.product_name as product_name, {$isOnline} as is_online, SUM(sale_items.qty) as qty, SUM(sale_items.qty * sale_items.price - sale_items.discount) as revenue, SUM((sale_items.price - sale_items.cost) * sale_items.qty - sale_items.discount) as profit")
            ->groupBy('sale_items.product_name')->groupByRaw($isOnline)
            ->get();

        $rows = [];
        $row = fn (string $name) => ['product_name' => $name,
            'offline_qty' => 0.0, 'offline_revenue' => 0.0, 'offline_profit' => 0.0,
            'online_qty' => 0.0, 'online_revenue' => 0.0, 'online_profit' => 0.0];
        foreach ($lines as $l) {
            $rows[$l->product_name] ??= $row($l->product_name);
            $c = (int) $l->is_online === 1 ? 'online' : 'offline';
            $rows[$l->product_name][$c.'_qty'] += (float) $l->qty;
            $rows[$l->product_name][$c.'_revenue'] += (float) $l->revenue;
            $rows[$l->product_name][$c.'_profit'] += (float) $l->profit;
        }

        // a returned piece comes off the product AND the channel its original sale belonged to (same rule as profitByChannel)
        $returns = SalesReturn::onLiveBills()->whereNotNull('sale_item_id')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with(['saleItem' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'sale_id', 'product_name')])->get()
            ->filter(fn (SalesReturn $r) => $r->saleItem !== null);
        // a piece sold at the sibling branch and taken back HERE still comes off this shop's product line — the profit
        // total already subtracts that refund, so the product table must too (Baby Park live: a ৳350 gap at shop 81)
        $types = $returns->isEmpty() ? collect() : Sale::withoutGlobalScopes()->whereIn('id', $returns->pluck('saleItem.sale_id')->unique())->pluck('sale_type', 'id');
        foreach ($returns as $r) {
            $name = $r->saleItem->product_name;
            $rows[$name] ??= $row($name);
            $c = ($types[$r->saleItem->sale_id] ?? null) === 'online' ? 'online' : 'offline';
            $rows[$name][$c.'_qty'] -= (float) $r->qty;
            $rows[$name][$c.'_revenue'] -= (float) $r->refund;
            $rows[$name][$c.'_profit'] -= (float) $r->refund - (float) ($r->cost ?? 0);
        }

        $out = collect($rows)->map(function ($r) {
            foreach (['qty', 'revenue', 'profit'] as $k) {
                $r['total_'.$k] = round($r['offline_'.$k] + $r['online_'.$k], 2);
                $r['offline_'.$k] = round($r['offline_'.$k], 2);
                $r['online_'.$k] = round($r['online_'.$k], 2);
            }

            return $r;
        })->sortByDesc('total_profit')->values()->take($limit)->all();

        $disc = Sale::query()->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw("CASE WHEN sale_type = 'online' THEN 'online' ELSE 'offline' END as channel, SUM(discount) as d")->groupBy('channel')->pluck('d', 'channel');
        $unallocated = ['offline' => round((float) ($disc['offline'] ?? 0), 2), 'online' => round((float) ($disc['online'] ?? 0), 2)];
        $unallocated['total'] = round($unallocated['offline'] + $unallocated['online'], 2);

        return ['rows' => $out, 'unallocated_discount' => $unallocated];
    }
}
