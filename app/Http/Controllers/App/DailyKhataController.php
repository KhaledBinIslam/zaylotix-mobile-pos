<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\Reports;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Http\Request;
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

        return Inertia::render('App/DailyKhata/Index', [
            'khata' => Reports::dailyKhata($shopIds, $from, $to),
            'branchOptions' => $branches,
            'filters' => ['branch' => count($shopIds) > 1 ? 'all' : (string) $shopIds[0], 'range' => $preset, 'from' => $from, 'to' => $to],
        ]);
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
