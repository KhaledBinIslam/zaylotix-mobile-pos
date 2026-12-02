<?php

namespace App\Support\Tables;

use App\Models\WorkPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Daily cash closing — every cashier shift: the cash it opened with, what the app's own cash record moved during the shift, what the
 * drawer should therefore hold, what the cashier actually counted at closing, and the difference (short / over / matched). These are
 * the shift's own saved figures (the close screen computed them at the moment of closing), so a shortage caught at closing is never lost.
 */
class CashClosingTable extends TableDefinition
{
    private const MOVED = '(work_periods.cash_balance_at_close - work_periods.cash_balance_at_open)';

    private const EXPECTED = '(work_periods.opening_cash + work_periods.cash_balance_at_close - work_periods.cash_balance_at_open)';

    public function key(): string
    {
        return 'cash-closing';
    }

    public function title(): array
    {
        return ['bn' => 'দৈনিক ক্যাশ ক্লোজিং (শিফট)', 'en' => 'Daily cash closing (shifts)'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতি শিফটে ক্যাশ কত দিয়ে শুরু, অ্যাপ অনুযায়ী কত থাকার কথা, ক্যাশিয়ার কত গুনেছে ও ঘাটতি/বাড়তি', 'en' => 'Per shift: opening cash, what the drawer should hold, what was counted, and the shortage or overage'];
    }

    public function note(): array
    {
        return [
            'bn' => '"অ্যাপ অনুযায়ী ক্যাশ নড়েছে" = শিফট চলার সময় অ্যাপের ক্যাশ ব্যালেন্সের পরিবর্তন (বিক্রি, খরচ, ফেরত সব মিলিয়ে)। থাকার কথা = শুরুর ক্যাশ + এই পরিবর্তন।',
            'en' => '"Moved in the app" is the change of the app\'s cash balance during the shift (sales, expenses, refunds together). Should hold = opening cash + that change.',
        ];
    }

    public function group(): string
    {
        return 'accounts';
    }

    public function ownerOnly(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'work_periods.opened_at'],
            ['key' => 'cashier', 'bn' => 'ক্যাশিয়ার', 'en' => 'Cashier', 'type' => 'text', 'sort' => 'users.name'],
            ['key' => 'opened', 'bn' => 'শুরু', 'en' => 'Opened', 'type' => 'text'],
            ['key' => 'closed', 'bn' => 'বন্ধ', 'en' => 'Closed', 'type' => 'text', 'sort' => 'work_periods.closed_at'],
            ['key' => 'opening', 'bn' => 'শুরুর ক্যাশ', 'en' => 'Opening cash', 'type' => 'money', 'sort' => 'work_periods.opening_cash'],
            ['key' => 'moved', 'bn' => 'অ্যাপ অনুযায়ী ক্যাশ নড়েছে', 'en' => 'Moved in the app', 'type' => 'money', 'sort' => self::MOVED],
            ['key' => 'expected', 'bn' => 'থাকার কথা', 'en' => 'Should hold', 'type' => 'money', 'sort' => self::EXPECTED],
            ['key' => 'counted', 'bn' => 'গোনা ক্যাশ', 'en' => 'Counted', 'type' => 'money', 'sort' => 'work_periods.closing_cash'],
            ['key' => 'variance', 'bn' => 'ঘাটতি / বাড়তি', 'en' => 'Short / over', 'type' => 'money', 'sort' => 'work_periods.variance'],
            ['key' => 'result', 'bn' => 'ফলাফল', 'en' => 'Result', 'type' => 'badge'],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return WorkPeriod::withoutGlobalScopes()->whereIn('work_periods.shop_id', $shopIds)
            ->leftJoin('users', 'users.id', '=', 'work_periods.opened_by')
            ->leftJoin('shops', 'shops.id', '=', 'work_periods.shop_id')
            ->select('work_periods.*', 'users.name as cashier_name', 'shops.name as branch_name');
    }

    public function searchable(): array
    {
        return ['users.name'];
    }

    public function dateColumn(): ?string
    {
        return 'work_periods.opened_at';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        return [
            ['key' => 'result', 'bn' => 'ফলাফল', 'en' => 'Result', 'options' => [
                ['value' => 'matched', 'bn' => 'হিসাব মিলেছে', 'en' => 'Matched'], ['value' => 'short', 'bn' => 'ঘাটতি', 'en' => 'Short'],
                ['value' => 'over', 'bn' => 'বাড়তি', 'en' => 'Over'], ['value' => 'open', 'bn' => 'এখনও চলছে', 'en' => 'Still open'],
            ]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key !== 'result') {
            return;
        }
        match ($value) {
            'open' => $q->whereNull('work_periods.closed_at'),
            'matched' => $q->whereNotNull('work_periods.closed_at')->where('work_periods.variance', 0),
            'short' => $q->where('work_periods.variance', '<', 0),
            'over' => $q->where('work_periods.variance', '>', 0),
            default => null,
        };
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($w) {
            $closed = $w->closed_at !== null;
            $variance = $closed ? round((float) $w->variance, 2) : null;
            $moved = $closed ? round((float) $w->cash_balance_at_close - (float) $w->cash_balance_at_open, 2) : null;

            return [
                '_id' => $w->id,
                'date' => substr((string) $w->opened_at, 0, 10), 'cashier' => $w->cashier_name ?: '—',
                'opened' => substr((string) $w->opened_at, 11, 5), 'closed' => $closed ? substr((string) $w->closed_at, 0, 16) : '—',
                'opening' => (float) $w->opening_cash, 'moved' => $moved, 'expected' => $closed ? round((float) $w->opening_cash + $moved, 2) : null,
                'counted' => $closed ? (float) $w->closing_cash : null, 'variance' => $variance,
                'result' => ! $closed ? ['v' => 'চলছে', 'badge' => 'blue'] : ($variance == 0 ? ['v' => 'মিলেছে ✅', 'badge' => 'green'] : ($variance < 0 ? ['v' => 'ঘাটতি', 'badge' => 'red'] : ['v' => 'বাড়তি', 'badge' => 'amber'])),
                'branch' => $w->branch_name,
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, [
            'count(*) as n',
            'coalesce(sum(case when work_periods.variance < 0 then work_periods.variance else 0 end), 0) as shortage',
            'coalesce(sum(case when work_periods.variance > 0 then work_periods.variance else 0 end), 0) as overage',
            'coalesce(sum(work_periods.variance), 0) as net',
        ]);

        return ['date' => (int) $t->n.' টি শিফট', 'variance' => round((float) $t->net, 2), 'result' => 'ঘাটতি ৳'.number_format(abs((float) $t->shortage), 2).' · বাড়তি ৳'.number_format((float) $t->overage, 2)];
    }
}
