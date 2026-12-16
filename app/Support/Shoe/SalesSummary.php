<?php

namespace App\Support\Shoe;

use App\Models\SalesReturn;
use App\Models\Shop;
use App\Support\Reports;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * New Valance (shoe_quick) — the sales summary page and its exports.
 *
 * ONE source of truth: the headline figures ARE Reports::combinedRangeStats() over the same shops and dates (so this page can never disagree with the
 * Reports screen or the Daily Khata). The tables below split those same figures up — per counter, per day, per payment mode, per article — and each
 * split is built so its rows add up to the headline:
 *   - per counter / per day: the same rule rangeStats uses (sales of live bills, minus returns of live bills, cost recovered on returns);
 *   - per article: the item lines, with two reconciling rows ("bill-level discount, VAT & other" and "returns") so the table's grand total is exactly
 *     the net sales, not an approximation. In a plain scenario (no bill-level discount, no VAT, no return) both rows are 0.
 *
 * A bill counts when it is live (not voided, counted in reports) and its `date` is in the range — a late-entered bill carries the day it was really
 * made on, so it lands in that day here too.
 *
 * Cost, cost of goods and profit are returned only when $withCost is true; when false the keys are absent.
 */
final class SalesSummary
{
    public const TOP_ARTICLES = 30;

    /** the shops this user may see: the whole business, or just the counter they are on */
    public static function shopIds(Shop $current, bool $all): array
    {
        return $all ? OldStock::shopIds(OldStock::rootOf($current)) : [(int) $current->id];
    }

    /**
     * The four headline figures only (the home screen's "today" card) — the SAME expressions as the first block of build(), so the home card and the
     * sales summary page can never disagree (ShoeSalesSummaryTest checks it), without build()'s per-counter / per-day / per-article queries.
     *
     * @return array{bills:int, pairs_sold:int, pairs_returned:int, net:float}
     */
    public static function headline(array $shopIds, string $from, string $to): array
    {
        $stats = Reports::combinedRangeStats($shopIds, $from, $to);
        $qty = DB::table('sales as s')->whereIn('s.shop_id', $shopIds)->whereNull('s.voided_at')->where('s.counted_in_reports', true)
            ->whereDate('s.date', '>=', $from)->whereDate('s.date', '<=', $to)
            ->join('sale_items as i', 'i.sale_id', '=', 's.id')->sum('i.qty');
        $returned = SalesReturn::withoutGlobalScopes()->onLiveBills()->whereIn('returns.shop_id', $shopIds)
            ->whereDate('returns.date', '>=', $from)->whereDate('returns.date', '<=', $to)->sum('qty');

        return [
            'bills' => (int) $stats['count'],
            'pairs_sold' => (int) round((float) $qty),
            'pairs_returned' => (int) round((float) $returned),
            'net' => round((float) $stats['salesAmt'], 2),
        ];
    }

    /** a named range, or a custom from/to; always from <= to, never in the future's absurd past */
    public static function range(?string $preset, ?string $from, ?string $to, ?Carbon $now = null): array
    {
        $now ??= now();
        $today = $now->copy()->startOfDay();
        switch ($preset) {
            case 'yesterday':
                $f = $t = $today->copy()->subDay();
                break;
            case 'week':
                $f = $today->copy()->subDays(6);
                $t = $today->copy();
                break;
            case 'month':
                $f = $today->copy()->subDays(29);
                $t = $today->copy();
                break;
            case 'custom':
                try {
                    $f = Carbon::parse((string) $from)->startOfDay();
                    $t = Carbon::parse((string) $to ?: (string) $from)->startOfDay();
                } catch (\Throwable) {
                    $f = $t = $today->copy();
                }
                if ($f->gt($t)) {
                    [$f, $t] = [$t, $f];
                }
                if ($f->diffInDays($t) > 366) {
                    $f = $t->copy()->subDays(366);
                }
                break;
            default:
                $preset = 'today';
                $f = $t = $today->copy();
        }

        return ['preset' => $preset ?: 'today', 'from' => $f->toDateString(), 'to' => $t->toDateString()];
    }

    /** @param int[] $shopIds */
    public static function build(array $shopIds, string $from, string $to, bool $withCost, bool $withStaff = false): array
    {
        $stats = Reports::combinedRangeStats($shopIds, $from, $to);

        $live = fn () => DB::table('sales as s')->whereIn('s.shop_id', $shopIds)->whereNull('s.voided_at')->where('s.counted_in_reports', true)
            ->whereDate('s.date', '>=', $from)->whereDate('s.date', '<=', $to);
        $liveItems = fn () => $live()->join('sale_items as i', 'i.sale_id', '=', 's.id');
        $returns = fn () => SalesReturn::withoutGlobalScopes()->onLiveBills()->whereIn('returns.shop_id', $shopIds)
            ->whereDate('returns.date', '>=', $from)->whereDate('returns.date', '<=', $to);

        // ---- headline ----
        $itemAgg = $liveItems()->selectRaw('COALESCE(SUM(i.qty),0) as qty, COALESCE(SUM(i.qty * i.price - i.discount),0) as rev, COALESCE(SUM(i.discount),0) as line_disc')->first();
        $billDisc = (float) $live()->sum('s.discount');
        $retAgg = $returns()->selectRaw('COALESCE(SUM(qty),0) as qty')->first();
        $netSales = round((float) $stats['salesAmt'], 2);
        $gross = round((float) $stats['grossSales'], 2);
        $retTotal = round((float) $stats['returnsTotal'], 2);

        $totals = [
            'bills' => (int) $stats['count'],
            'pairs_sold' => (int) round((float) $itemAgg->qty),
            'pairs_returned' => (int) round((float) $retAgg->qty),
            'gross' => $gross,
            'returns' => $retTotal,
            'net' => $netSales,
            'discount' => round($billDisc + (float) $itemAgg->line_disc, 2),
        ];
        if ($withCost) {
            $totals['cogs'] = round((float) $stats['cogs'], 2);
            $totals['profit'] = round($netSales - (float) $stats['cogs'], 2);
        }

        // ---- per counter ----
        $names = Shop::withoutGlobalScopes()->whereIn('id', $shopIds)->pluck('name', 'id');
        $sBy = $live()->selectRaw("s.shop_id, SUM(CASE WHEN s.sale_type != 'exchange' THEN 1 ELSE 0 END) as bills, SUM(s.total) as gross, SUM(s.profit) as profit")->groupBy('s.shop_id')->get()->keyBy('shop_id');
        $rBy = $returns()->selectRaw('returns.shop_id, SUM(returns.refund) as refund, SUM(returns.cost) as cost')->groupBy('returns.shop_id')->get()->keyBy('shop_id');
        $pairsBy = $liveItems()->selectRaw('s.shop_id, SUM(i.qty) as qty')->groupBy('s.shop_id')->pluck('qty', 'shop_id');
        $counters = [];
        foreach ($shopIds as $id) {
            $s = $sBy->get($id);
            $r = $rBy->get($id);
            if (! $s && ! $r) {
                continue;
            }
            $g = (float) ($s->gross ?? 0);
            $ref = (float) ($r->refund ?? 0);
            $row = ['shop_id' => (int) $id, 'name' => (string) ($names[$id] ?? '—'), 'bills' => (int) ($s->bills ?? 0), 'pairs' => (int) round((float) ($pairsBy[$id] ?? 0)), 'gross' => round($g, 2), 'returns' => round($ref, 2), 'net' => round($g - $ref, 2)];
            if ($withCost) {
                $row['profit'] = round(($g - $ref) - (($g - (float) ($s->profit ?? 0)) - (float) ($r->cost ?? 0)), 2);
            }
            $counters[] = $row;
        }
        usort($counters, fn ($a, $b) => $b['net'] <=> $a['net']);

        // ---- per staff login (feature shoe_staff_sales: "Counter 1", "Counter 2") ----
        // Same rule as the headline: live bills of the range, minus the range's returns — a return comes off the counter that made the bill.
        $staff = [];
        if ($withStaff) {
            $uS = $live()->selectRaw("COALESCE(s.user_id, 0) as uid, SUM(CASE WHEN s.sale_type != 'exchange' THEN 1 ELSE 0 END) as bills, SUM(s.total) as gross, SUM(s.profit) as profit")->groupBy('uid')->get()->keyBy('uid');
            $uR = $returns()->join('sales as rs', 'rs.id', '=', 'returns.sale_id')->selectRaw('COALESCE(rs.user_id, 0) as uid, SUM(returns.refund) as refund, SUM(returns.cost) as cost')->groupBy('uid')->get()->keyBy('uid');
            $uPairs = $liveItems()->selectRaw('COALESCE(s.user_id, 0) as uid, SUM(i.qty) as qty')->groupBy('uid')->pluck('qty', 'uid');
            $uPay = $live()->join('sale_payments as p', 'p.sale_id', '=', 's.id')->selectRaw('COALESCE(s.user_id, 0) as uid, p.method as method, SUM(p.amount) as amt')->groupBy('uid', 'method')->get()->groupBy('uid');
            $ids = $uS->keys()->merge($uR->keys())->map(fn ($v) => (int) $v)->unique()->values();
            $userNames = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
            foreach ($ids as $uid) {
                $s = $uS->get($uid);
                $r = $uR->get($uid);
                $g = (float) ($s->gross ?? 0);
                $ref = (float) ($r->refund ?? 0);
                $row = [
                    'user_id' => $uid, 'name' => (string) ($userNames[$uid] ?? '—'),
                    'bills' => (int) ($s->bills ?? 0), 'pairs' => (int) round((float) ($uPairs[$uid] ?? 0)),
                    'gross' => round($g, 2), 'returns' => round($ref, 2), 'net' => round($g - $ref, 2),
                    'methods' => collect($uPay->get($uid, []))->map(fn ($p) => ['mode' => (string) $p->method, 'total' => round((float) $p->amt, 2)])->sortByDesc('total')->values()->all(),
                ];
                if ($withCost) {
                    $row['profit'] = round(($g - $ref) - (($g - (float) ($s->profit ?? 0)) - (float) ($r->cost ?? 0)), 2);
                }
                $staff[] = $row;
            }
            usort($staff, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        }

        // ---- per day ----
        $sDay = $live()->selectRaw("DATE(s.date) as d, SUM(CASE WHEN s.sale_type != 'exchange' THEN 1 ELSE 0 END) as bills, SUM(s.total) as gross, SUM(s.profit) as profit")->groupBy('d')->get()->keyBy('d');
        $rDay = $returns()->selectRaw('DATE(returns.date) as d, SUM(returns.refund) as refund, SUM(returns.cost) as cost')->groupBy('d')->get()->keyBy('d');
        $days = [];
        foreach ($sDay->keys()->merge($rDay->keys())->unique()->sortDesc() as $d) {
            $s = $sDay->get($d);
            $r = $rDay->get($d);
            $g = (float) ($s->gross ?? 0);
            $ref = (float) ($r->refund ?? 0);
            $row = ['date' => (string) $d, 'bills' => (int) ($s->bills ?? 0), 'gross' => round($g, 2), 'returns' => round($ref, 2), 'net' => round($g - $ref, 2)];
            if ($withCost) {
                $row['profit'] = round(($g - $ref) - (($g - (float) ($s->profit ?? 0)) - (float) ($r->cost ?? 0)), 2);
            }
            $days[] = $row;
        }

        // ---- per payment mode (the bill totals; returns are not split by mode) ----
        $payments = $live()->selectRaw('s.payment_mode as mode, COUNT(*) as bills, SUM(s.total) as total')->groupBy('s.payment_mode')->orderByDesc('total')->get()
            ->map(fn ($r) => ['mode' => (string) $r->mode, 'bills' => (int) $r->bills, 'total' => round((float) $r->total, 2)])->all();

        // ---- per article, with reconciling rows ----
        $art = $liveItems()->selectRaw('i.product_name as name, SUM(i.qty) as qty, SUM(i.qty * i.price - i.discount) as revenue, SUM(i.qty * i.cost) as cost')
            ->groupBy('i.product_name')->orderByDesc('qty')->orderBy('i.product_name')->get();
        $top = $art->take(self::TOP_ARTICLES);
        $articles = $top->map(function ($r) use ($withCost) {
            $row = ['name' => (string) $r->name, 'pairs' => (int) round((float) $r->qty), 'revenue' => round((float) $r->revenue, 2)];
            if ($withCost) {
                $row['profit'] = round((float) $r->revenue - (float) $r->cost, 2);
            }

            return $row;
        })->values()->all();
        $othersRev = round((float) $art->skip(self::TOP_ARTICLES)->sum('revenue'), 2);
        $othersQty = (int) round((float) $art->skip(self::TOP_ARTICLES)->sum('qty'));
        $itemsTotal = round((float) $itemAgg->rev, 2);
        $reconcile = [
            'items_total' => $itemsTotal,
            'others_pairs' => $othersQty,
            'others_revenue' => $othersRev,
            // sale.total is the item lines minus the bill-level discount plus VAT / service charge: whatever is left is exactly that, by definition
            'bill_adjust' => round($gross - $itemsTotal, 2),
            'returns' => -$retTotal,
            'grand' => round($itemsTotal + ($gross - $itemsTotal) - $retTotal, 2),
        ];

        return [
            'from' => $from, 'to' => $to,
            'totals' => $totals, 'counters' => $counters, 'days' => $days, 'payments' => $payments,
            'articles' => $articles, 'reconcile' => $reconcile,
        ] + ($withStaff ? ['staff' => $staff] : []);
    }

    /** CSV rows for the export (sections separated by an empty row) */
    public static function csvRows(array $d, bool $withCost): array
    {
        $t = $d['totals'];
        $head = ['বিল', 'বিক্রিত জোড়া', 'ফেরত জোড়া', 'মোট বিক্রি', 'ফেরত', 'নিট বিক্রি', 'ছাড়'];
        $line = [$t['bills'], $t['pairs_sold'], $t['pairs_returned'], $t['gross'], $t['returns'], $t['net'], $t['discount']];
        if ($withCost) {
            $head = array_merge($head, ['পণ্যের খরচ', 'লাভ']);
            $line = array_merge($line, [$t['cogs'], $t['profit']]);
        }
        $rows = [['বিক্রির সারাংশ', $d['from'], $d['to']], [], $head, $line, []];
        if (empty($d['single'])) {
            $rows[] = ['কাউন্টার'];
            $rows[] = array_merge(['নাম', 'বিল', 'জোড়া', 'মোট', 'ফেরত', 'নিট'], $withCost ? ['লাভ'] : []);
            foreach ($d['counters'] as $c) {
                $rows[] = array_merge([$c['name'], $c['bills'], $c['pairs'], $c['gross'], $c['returns'], $c['net']], $withCost ? [$c['profit']] : []);
            }
            $rows[] = [];
        }
        if (! empty($d['staff'])) {
            $rows[] = ['স্টাফ / কাউন্টার অনুযায়ী'];
            $rows[] = array_merge(['নাম', 'বিল', 'জোড়া', 'মোট', 'ফেরত', 'নিট'], $withCost ? ['লাভ'] : []);
            foreach ($d['staff'] as $c) {
                $rows[] = array_merge([$c['name'], $c['bills'], $c['pairs'], $c['gross'], $c['returns'], $c['net']], $withCost ? [$c['profit']] : []);
            }
            $rows[] = [];
        }
        $rows[] = ['দিনভিত্তিক'];
        $rows[] = array_merge(['তারিখ', 'বিল', 'মোট', 'ফেরত', 'নিট'], $withCost ? ['লাভ'] : []);
        foreach ($d['days'] as $x) {
            $rows[] = array_merge([$x['date'], $x['bills'], $x['gross'], $x['returns'], $x['net']], $withCost ? [$x['profit']] : []);
        }
        $rows[] = [];
        $rows[] = ['পেমেন্ট'];
        $rows[] = ['মাধ্যম', 'বিল', 'মোট'];
        foreach ($d['payments'] as $p) {
            $rows[] = [$p['mode'], $p['bills'], $p['total']];
        }
        $rows[] = [];
        $rows[] = ['আর্টিকেলভিত্তিক'];
        $rows[] = array_merge(['আর্টিকেল', 'জোড়া', 'বিক্রি'], $withCost ? ['লাভ'] : []);
        foreach ($d['articles'] as $a) {
            $rows[] = array_merge([$a['name'], $a['pairs'], $a['revenue']], $withCost ? [$a['profit']] : []);
        }
        $r = $d['reconcile'];
        if ($r['others_pairs'] > 0) {
            $rows[] = array_merge(['অন্যান্য আর্টিকেল', $r['others_pairs'], $r['others_revenue']], $withCost ? [''] : []);
        }
        $rows[] = array_merge(['বিল-পর্যায়ের ছাড়, ভ্যাট ও অন্যান্য', '', $r['bill_adjust']], $withCost ? [''] : []);
        $rows[] = array_merge(['ফেরত', '', $r['returns']], $withCost ? [''] : []);
        $rows[] = array_merge(['নিট বিক্রি', '', $r['grand']], $withCost ? [''] : []);

        return $rows;
    }
}
