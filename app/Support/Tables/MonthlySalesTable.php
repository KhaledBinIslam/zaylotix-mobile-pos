<?php

namespace App\Support\Tables;

use Illuminate\Http\Request;

/**
 * Month-by-month sales summary — the daily summary's days added up per calendar month, so a month's figures are exactly the sum of its
 * days (and therefore of the Profit & Loss for that month). A month cut by the range's edges only contains the days inside the range.
 */
class MonthlySalesTable extends DailySalesTable
{
    public function key(): string
    {
        return 'monthly-sales';
    }

    public function title(): array
    {
        return ['bn' => 'মাসিক বিক্রির সারসংক্ষেপ', 'en' => 'Monthly sales summary'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতি মাসের বিল, বিক্রি, মুনাফা, খরচ ও নিট মুনাফা', 'en' => 'Bills, sales, profit, expenses and net profit for every month'];
    }

    public function note(): array
    {
        return [
            'bn' => 'বাতিল বিল ধরা হয়নি। মাসের প্রতিটি সংখ্যা সেই মাসের দৈনিক সংখ্যার যোগফল।',
            'en' => 'Voided bills are not counted. Every month figure is the sum of that month\'s days.',
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'month', 'bn' => 'মাস', 'en' => 'Month', 'type' => 'text'],
            ['key' => 'days', 'bn' => 'দিন', 'en' => 'Days', 'type' => 'number', 'hidden' => true],
            ['key' => 'count', 'bn' => 'বিল', 'en' => 'Bills', 'type' => 'number'],
            ['key' => 'gross_sales', 'bn' => 'মোট বিক্রি', 'en' => 'Gross sales', 'type' => 'money'],
            ['key' => 'returns', 'bn' => 'ফেরত', 'en' => 'Refunds', 'type' => 'money'],
            ['key' => 'sales', 'bn' => 'নিট বিক্রি', 'en' => 'Net sales', 'type' => 'money'],
            ['key' => 'avg', 'bn' => 'গড় বিল', 'en' => 'Average bill', 'type' => 'money', 'hidden' => true],
            ['key' => 'gross_profit', 'bn' => 'মোট মুনাফা', 'en' => 'Gross profit', 'type' => 'money'],
            ['key' => 'expense', 'bn' => 'খরচ', 'en' => 'Expenses', 'type' => 'money'],
            ['key' => 'damage', 'bn' => 'নষ্ট/ক্ষতি', 'en' => 'Damage', 'type' => 'money', 'hidden' => true],
            ['key' => 'net', 'bn' => 'নিট মুনাফা', 'en' => 'Net profit', 'type' => 'money'],
            ['key' => 'margin', 'bn' => 'নিট মার্জিন %', 'en' => 'Net margin %', 'type' => 'percent'],
        ];
    }

    /** nothing chosen = the last 12 months (this month included) */
    public function range(Request $request): array
    {
        return [$request->query('from') ?: now()->subMonths(11)->startOfMonth()->toDateString(), $request->query('to') ?: now()->toDateString()];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $k = $this->days($shopIds, $from, $to);

        $months = [];
        foreach ($k['rows'] as $d) { // newest day first, so the months come out newest first too
            $m = substr($d['date'], 0, 7);
            $months[$m] ??= ['month' => $m, 'days' => 0, 'count' => 0, 'gross_sales' => 0.0, 'returns' => 0.0, 'sales' => 0.0, 'gross_profit' => 0.0, 'expense' => 0.0, 'damage' => 0.0, 'net' => 0.0];
            $months[$m]['days']++;
            foreach (['count', 'gross_sales', 'returns', 'sales', 'gross_profit', 'expense', 'damage', 'net'] as $f) {
                $months[$m][$f] += $d[$f];
            }
        }

        $rows = [];
        foreach ($months as $m) {
            foreach (['gross_sales', 'returns', 'sales', 'gross_profit', 'expense', 'damage', 'net'] as $f) {
                $m[$f] = round($m[$f], 2);
            }
            $rows[] = $m + ['avg' => $this->averageBill($m['gross_sales'], (int) $m['count']), 'margin' => $this->pct($m['net'], $m['sales'])];
        }

        $t = $k['totals'];

        return ['rows' => $rows, 'summary' => ['month' => count($rows).' মাস'] + $t + ['avg' => $this->averageBill($t['gross_sales'], (int) $t['count']), 'margin' => $this->pct($t['net'], $t['sales'])]];
    }
}
