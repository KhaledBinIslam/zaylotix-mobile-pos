<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\Controller;
use App\Support\Shoe\CsvDownload;
use App\Support\Shoe\SalesSummary;
use App\Support\Shoe\ShoePdf;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — the sales summary and its CSV / PDF exports. Behind `feature:shoe_quick`; the grant is `reports` OR `sales_history` (a route
 * takes one key, so it is checked here). The export needs exactly the page's own permission. Cost and profit show only with `reports` or `accounts`.
 * The whole business is summed by the owner and by anyone on the head office; a counter's own staff see their counter.
 */
class ShoeSalesController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizePage();
        [$shop, $data, $meta] = $this->data($request);

        return Inertia::render('App/Shoe/Sales', [
            'data' => $data,
            'range' => ['preset' => $meta['preset'], 'from' => $meta['from'], 'to' => $meta['to']],
            'scope' => $meta['all'] ? 'all' : 'this',
            'canPickScope' => $meta['canPickScope'],
            'counterName' => $shop->name,
            'withCost' => $meta['withCost'],
        ]);
    }

    public function export(Request $request, string $format)
    {
        abort_unless(in_array($format, ['csv', 'pdf'], true), 404);
        $this->authorizePage();
        [$shop, $data, $meta] = $this->data($request);
        $name = 'sales-'.$meta['from'].($meta['from'] === $meta['to'] ? '' : '_'.$meta['to']);

        if ($format === 'csv') {
            return CsvDownload::make($name.'.csv', SalesSummary::csvRows($data, $meta['withCost']));
        }

        return response(ShoePdf::sales(\App\Support\Shoe\OldStock::rootOf($shop), $data, $meta['withCost']), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"',
        ]);
    }

    private function authorizePage(): void
    {
        $u = Auth::guard('web')->user();
        abort_unless($u && ($u->hasPermission('reports') || $u->hasPermission('sales_history')), 403, 'এই অংশে প্রবেশের অনুমতি আপনার নেই। দোকান মালিকের সাথে কথা বলুন।');
    }

    /** @return array{0: \App\Models\Shop, 1: array<string,mixed>, 2: array<string,mixed>} */
    private function data(Request $request): array
    {
        $u = Auth::guard('web')->user();
        $shop = Tenancy::shop();
        // a counter's own staff see their counter; the owner (wherever they are) and the head office see the whole business and may narrow to this counter
        $canPickScope = $u->isOwner() || $shop->parent_shop_id === null;
        $all = $canPickScope && $request->query('scope', 'all') !== 'this';
        $range = SalesSummary::range($request->query('preset'), $request->query('from'), $request->query('to'));
        $withCost = $u->hasPermission('reports') || $u->hasPermission('accounts');
        $data = SalesSummary::build(SalesSummary::shopIds($shop, $all), $range['from'], $range['to'], $withCost, (bool) $shop->hasFeature('shoe_staff_sales'));
        // one outlet with no counters: the exports leave out the "by counter" section
        $data['single'] = count(SalesSummary::shopIds($shop, true)) <= 1;

        return [$shop, $data, $range + ['all' => $all, 'canPickScope' => $canPickScope, 'withCost' => $withCost]];
    }
}
