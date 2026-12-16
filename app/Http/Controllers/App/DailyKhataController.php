<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\Reports;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * "দৈনিক খাতা" — a day-by-day table of sales, expense and profit for the shop (every shop and branch has it). An owner
 * with several branches can also pick one branch or "all branches together". The numbers come from Reports::dailyKhata(),
 * which applies the same rules as the Reports page for every single day, so the rows add up to that page's totals.
 */
class DailyKhataController extends Controller
{
    public function index(Request $request)
    {
        $shop = Tenancy::shop();
        $user = $request->user();

        // who may look at which shops: an owner sees the whole business (every branch); anyone else only their own shop
        $allowed = $user->role === 'owner' ? Tenancy::businessShopIds($shop->id) : [$shop->id];
        $branches = Shop::withoutGlobalScopes()->whereIn('id', $allowed)->orderBy('id')->get(['id', 'name'])
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values();

        $branch = $request->get('branch', (string) $shop->id);
        $shopIds = $branch === 'all' && count($allowed) > 1
            ? $allowed
            : [in_array((int) $branch, $allowed, true) ? (int) $branch : $shop->id];

        $preset = $request->get('range', 'month');
        [$from, $to] = match ($preset) {
            'today' => [now()->toDateString(), now()->toDateString()],
            'week' => [now()->subDays(6)->toDateString(), now()->toDateString()],
            'lastmonth' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'custom' => [$this->day($request->get('from')) ?? now()->startOfMonth()->toDateString(), $this->day($request->get('to')) ?? now()->toDateString()],
            default => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        };
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        // a table of more than a year of days is not a khata; cap it so one request stays small
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366) {
            $from = Carbon::parse($to)->subDays(366)->toDateString();
        }

        // The cash side of the khata — cash in hand, cash taken out — is the Accounts screen's information, so it goes only to someone who may
        // open Accounts (and only where the shop has that feature); everyone else gets exactly the khata they always had.
        $cashAllowed = $user->hasPermission('accounts') && $shop->hasFeature('accounts');

        // closures: a live refresh of just these two (the screen polls them) never runs the other queries
        return Inertia::render('App/DailyKhata/Index', [
            'khata' => fn () => $this->khata($shopIds, $from, $to, $cashAllowed),
            'cashBox' => fn () => $cashAllowed ? $this->cashBox($shopIds, $from, $to, $user, $shop) : null,
            'branchOptions' => $branches,
            'filters' => ['branch' => count($shopIds) > 1 ? 'all' : (string) $shopIds[0], 'range' => $preset, 'from' => $from, 'to' => $to],
        ]);
    }

    /** The day-by-day table; with cash access every day (and the total) also carries what was taken out of the till that day. */
    private function khata(array $shopIds, string $from, string $to, bool $withCash): array
    {
        $khata = Reports::dailyKhata($shopIds, $from, $to);
        // feature khata_sale_profit: this owner reads "net profit" as what the sales earned; expense and damage stay in their own column
        if ($this->saleProfitOnly()) {
            foreach ($khata['rows'] as $i => $row) {
                $khata['rows'][$i]['net'] = $row['gross_profit'];
            }
            $khata['totals']['net'] = $khata['totals']['gross_profit'];
        }
        if (! $withCash) {
            return $khata;
        }

        $taken = Reports::cashTaken($shopIds, $from, $to);
        foreach ($khata['rows'] as &$row) {
            $row['withdraw'] = (float) ($taken['by_day'][$row['date']] ?? 0);
        }
        unset($row);
        $khata['totals']['withdraw'] = $taken['total'];

        return $khata;
    }

    /**
     * Cash in hand and the bank balance RIGHT NOW (the same two figures the Accounts page and the cash ledger show — shops.cash_balance /
     * bank_balance, summed over the chosen branches), plus who took what out of the till in the chosen period.
     */
    private function cashBox(array $shopIds, string $from, string $to, $user, Shop $shop): array
    {
        $balances = DB::table('shops')->whereIn('id', $shopIds)->selectRaw('COALESCE(SUM(cash_balance), 0) as cash, COALESCE(SUM(bank_balance), 0) as bank')->first();
        $names = count($shopIds) > 1 ? Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->pluck('name', 'id') : collect();
        $taken = Reports::cashTaken($shopIds, $from, $to);

        return [
            'cash' => round((float) $balances->cash, 2),
            'bank' => round((float) $balances->bank, 2),
            'can_expense' => $user->hasPermission('expenses') && $shop->hasFeature('expenses'),
            'entries' => array_map(fn ($e) => $e + ['branch' => $names->get($e['shop_id'])], $taken['entries']),
        ];
    }

    private function saleProfitOnly(): bool
    {
        return (bool) Tenancy::shop()?->hasFeature('khata_sale_profit');
    }

    private function day(?string $value): ?string
    {
        try {
            return $value ? Carbon::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
