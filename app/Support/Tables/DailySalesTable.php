<?php

namespace App\Support\Tables;

use App\Support\Reports;
use Illuminate\Http\Request;

/**
 * Day-by-day sales summary: bills, gross sales, refunds, net sales, gross profit, expenses, damage and net profit for every calendar
 * day of the range (days with no sales included, so there are no gaps). Each day is Reports::dailyKhata() — the same rule the Reports
 * page uses for a whole range — so the rows always add up to the Profit & Loss of the same period.
 */
class DailySalesTable extends StatementTable
{
    /** the longest span one screen builds (days) — a wider range is cut to its most recent part */
    protected const MAX_DAYS = 731;

    public function key(): string
    {
        return 'daily-sales';
    }

    public function title(): array
    {
        return ['bn' => 'দৈনিক বিক্রির সারসংক্ষেপ', 'en' => 'Daily sales summary'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিদিনের বিল, বিক্রি, ফেরত, মুনাফা, খরচ ও নিট মুনাফা', 'en' => 'Bills, sales, refunds, profit, expenses and net profit for every day'];
    }

    public function note(): array
    {
        return [
            'bn' => 'বাতিল বিল ধরা হয়নি। সর্বোচ্চ ২ বছরের দিন এক পেজে দেখায়। মাসের হিসাবের জন্য "মাসিক বিক্রির সারসংক্ষেপ" দেখুন।',
            'en' => 'Voided bills are not counted. A screen shows at most two years of days; use the monthly summary for longer spans.',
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
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date'],
            ['key' => 'count', 'bn' => 'বিল', 'en' => 'Bills', 'type' => 'number'],
            ['key' => 'gross_sales', 'bn' => 'মোট বিক্রি', 'en' => 'Gross sales', 'type' => 'money'],
            ['key' => 'returns', 'bn' => 'ফেরত', 'en' => 'Refunds', 'type' => 'money'],
            ['key' => 'sales', 'bn' => 'নিট বিক্রি', 'en' => 'Net sales', 'type' => 'money'],
            ['key' => 'avg', 'bn' => 'গড় বিল', 'en' => 'Average bill', 'type' => 'money', 'hidden' => true],
            ['key' => 'gross_profit', 'bn' => 'মোট মুনাফা', 'en' => 'Gross profit', 'type' => 'money'],
            ['key' => 'expense', 'bn' => 'খরচ', 'en' => 'Expenses', 'type' => 'money'],
            ['key' => 'damage', 'bn' => 'নষ্ট/ক্ষতি', 'en' => 'Damage', 'type' => 'money', 'hidden' => true],
            ['key' => 'net', 'bn' => 'নিট মুনাফা', 'en' => 'Net profit', 'type' => 'money'],
        ];
    }

    public function showsDateFilter(): bool
    {
        return true;
    }

    /** nothing chosen = the last 30 days */
    public function range(Request $request): array
    {
        return [$request->query('from') ?: now()->subDays(29)->toDateString(), $request->query('to') ?: now()->toDateString()];
    }

    /** the day rows of the range, newest first, and the totals of those same rows */
    protected function days(array $shopIds, string $from, string $to): array
    {
        $floor = \Carbon\Carbon::parse($to)->subDays(self::MAX_DAYS - 1)->toDateString();
        if ($from < $floor) {
            $from = $floor;
        }

        return Reports::dailyKhata($shopIds, $from, $to);
    }

    protected function averageBill(float $gross, int $count): float
    {
        return $count > 0 ? round($gross / $count, 2) : 0.0;
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $k = $this->days($shopIds, $from, $to);
        $rows = array_map(fn ($d) => $d + ['avg' => $this->averageBill($d['gross_sales'], $d['count'])], $k['rows']);
        $t = $k['totals'];

        return ['rows' => $rows, 'summary' => ['date' => count($rows).' দিন'] + $t + ['avg' => $this->averageBill($t['gross_sales'], (int) $t['count'])]];
    }
}
