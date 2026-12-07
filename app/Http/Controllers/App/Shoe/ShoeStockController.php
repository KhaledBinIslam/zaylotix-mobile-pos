<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\Controller;
use App\Support\Shoe\CsvDownload;
use App\Support\Shoe\OldStock;
use App\Support\Shoe\ShoePdf;
use App\Support\Shoe\StockReport;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — the available-stock page and its CSV / PDF exports. Behind `feature:shoe_quick` and `perm:stock` (routes/shoe/reports.php).
 * The export needs exactly the page's own permission. Purchase cost and the cost value show only to a user with the `accounts` grant (the owner has all).
 */
class ShoeStockController extends Controller
{
    public function index(Request $request)
    {
        $shop = Tenancy::shop();
        $root = OldStock::rootOf($shop);
        // the lazy once-a-day old-stock evaluation: never for a business without the switch, never allowed to break this page
        OldStock::runLazily($shop);

        $withCost = $this->canSeeCost();
        $f = StockReport::filters($request->query());
        $page = StockReport::page($root, $f, $withCost, max(1, (int) $request->query('page', 1)));

        // 10 minutes of cache: the warning line is a heads-up, and recomputing every colour x size's last activity on each page view is not needed for that
        $warn = Cache::remember('shoe_oldstock_warn:'.$root->id, 600, function () use ($root) {
            $w = OldStock::warnings($root);

            return ['count' => $w->count(), 'pairs' => (int) $w->sum('stock')];
        });

        return Inertia::render('App/Shoe/Stock', [
            'filters' => $f,
            'summary' => StockReport::summary($root, $f, $withCost),
            'articles' => $page,
            'facets' => StockReport::facets($root),
            'withCost' => $withCost,
            'canAdd' => $shop?->parent_shop_id === null, // a counter looks at the shared stock; articles are added at the head office
            'oldStockWarning' => $warn + ['days' => OldStock::WARN_DAYS, 'months' => OldStock::MONTHS],
            'exportQuery' => array_filter($f, fn ($v) => $v !== '' && $v !== null),
        ]);
    }

    public function export(Request $request, string $format)
    {
        abort_unless(in_array($format, ['csv', 'pdf'], true), 404);
        $shop = Tenancy::shop();
        $root = OldStock::rootOf($shop);
        $withCost = $this->canSeeCost();
        $f = StockReport::filters($request->query());
        $articles = StockReport::all($root, $f, $withCost);
        $name = 'stock-'.now()->format('Y-m-d');

        if ($format === 'csv') {
            return CsvDownload::make($name.'.csv', array_merge([StockReport::exportHeader($withCost)], StockReport::exportRows($articles, $withCost)));
        }

        $summary = StockReport::summary($root, $f, $withCost);
        $text = array_values(array_filter([
            $f['q'] !== '' ? 'খোঁজ: '.$f['q'] : null,
            $f['color'] !== '' ? 'রং: '.$f['color'] : null,
            $f['size'] !== '' ? 'সাইজ: '.$f['size'] : null,
            $f['status'] !== '' ? ['in' => 'আছে', 'low' => 'কম', 'out' => 'শেষ'][$f['status']] : null,
        ]));
        $pdf = ShoePdf::stock($root, $articles, $summary, $withCost, $text);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"']);
    }

    /** purchase cost is the shop's margin: it needs the same grant the accounts section does */
    private function canSeeCost(): bool
    {
        return (bool) Auth::guard('web')->user()?->hasPermission('accounts');
    }
}
