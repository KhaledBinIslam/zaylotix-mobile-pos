<?php

namespace App\Http\Controllers\App;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\Tables\StatementTable;
use App\Support\Tables\TableDefinition;
use App\Support\Tables\TableRegistry;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The one screen behind every data table (see Support\Tables\TableDefinition): search, date range, branch, filters, sorting,
 * paging, page size, CSV / Excel export. A person only reaches a table they have the permission and the feature for.
 */
class DataTableController extends Controller
{
    private const PAGE_SIZES = [10, 25, 50, 100];

    private const EXPORT_LIMIT = 50000;

    public function index(Request $request)
    {
        $shop = Tenancy::shop();
        $user = $request->user();
        $tables = collect(TableRegistry::all())
            ->filter(fn (TableDefinition $d) => $this->allowed($d, $shop, $user))
            ->map(fn (TableDefinition $d) => ['key' => $d->key(), 'title' => $d->title(), 'description' => $d->description(), 'group' => $d->group()])
            ->values();

        return Inertia::render('App/Tables/Index', ['tables' => $tables]);
    }

    public function show(Request $request, string $key)
    {
        $def = TableRegistry::find($key);
        abort_unless($def, 404);
        $shop = Tenancy::shop();
        $user = $request->user();
        abort_unless($this->allowed($def, $shop, $user), 403);

        [$shopIds, $branches] = $this->branches($request, $shop, $user);
        if ($def->singleBranch() && count($shopIds) > 1) {
            $shopIds = [$shop->id];
        }
        if ($def instanceof StatementTable) {
            return $this->showStatement($request, $def, $shopIds, $branches);
        }
        $q = $def->query($shopIds, $request);

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $def->search($q, $search);
        }

        [$from, $to] = $def->range($request);
        if ($def->dateColumn()) {
            $from && $q->whereDate($def->dateColumn(), '>=', $from);
            $to && $q->whereDate($def->dateColumn(), '<=', $to);
        }

        $chosen = (array) $request->query('filters', []);
        $filters = $def->filters($shopIds);
        foreach ($filters as $f) {
            $v = $chosen[$f['key']] ?? ($f['default'] ?? null);
            if ($v !== null && $v !== '' && collect($f['options'])->contains('value', (string) $v)) {
                $def->applyFilter($q, $f['key'], (string) $v, $request);
            }
        }

        $summary = $def->summary(clone $q);

        // sorting: only by a column the definition says the database can sort
        $columns = collect($def->columns());
        [$defKey, $defDir] = $def->defaultSort();
        $sortKey = (string) $request->query('sort', $defKey);
        $col = $columns->firstWhere('key', $sortKey);
        if (! $col || empty($col['sort'])) {
            $sortKey = $defKey;
            $col = $columns->firstWhere('key', $sortKey);
        }
        $dir = strtolower((string) $request->query('dir', $defDir)) === 'asc' ? 'asc' : 'desc';
        if ($col && ! empty($col['sort'])) {
            $q->orderByRaw($col['sort'].' '.$dir);
        }
        if ($tie = $def->tieBreaker($q)) {
            $q->orderBy($tie, 'desc');
        }

        if (in_array($request->query('export'), ['csv', 'xlsx'], true)) {
            return $this->export($def, $q, $shopIds, $columns, (string) $request->query('export'), $request);
        }

        $perPage = (int) $request->query('per_page', 25);
        $perPage = in_array($perPage, self::PAGE_SIZES, true) ? $perPage : 25;
        $page = $q->paginate($perPage)->withQueryString();
        $rows = $def->rows($page->getCollection(), $shopIds);

        return Inertia::render('App/Tables/Show', [
            'def' => [
                'key' => $def->key(), 'title' => $def->title(), 'description' => $def->description(),
                'columns' => $columns->map(fn ($c) => collect($c)->except('sort')->put('sortable', ! empty($c['sort']))->all())->values(),
                'filters' => $filters, 'showsDate' => $def->showsDateFilter(), 'statement' => false, 'singleBranch' => false, 'note' => $def->note(), 'how' => $def->how(),
            ],
            'rows' => $rows,
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'summary' => $summary,
            'state' => [
                'q' => $search, 'from' => $from, 'to' => $to, 'sort' => $sortKey, 'dir' => $dir, 'per_page' => $perPage,
                'filters' => collect($filters)->mapWithKeys(fn ($f) => [$f['key'] => (string) ($chosen[$f['key']] ?? ($f['default'] ?? ''))])->all(),
                'branch' => count($shopIds) > 1 ? 'all' : (string) $shopIds[0],
            ],
            'branchOptions' => $branches,
            'pageSizes' => self::PAGE_SIZES,
        ]);
    }

    /**
     * A statement (profit & loss, balance sheet, day-by-day summary): every computed line at once, so no search, sorting or paging —
     * but the same date range, branch, filters, column choice, CSV / Excel and print as every other table.
     */
    private function showStatement(Request $request, StatementTable $def, array $shopIds, array $branches)
    {
        [$from, $to] = $def->range($request);
        $chosen = (array) $request->query('filters', []);
        $filters = $def->filters($shopIds);
        $picked = [];
        foreach ($filters as $f) {
            $v = $chosen[$f['key']] ?? ($f['default'] ?? null);
            if ($v !== null && $v !== '' && collect($f['options'])->contains('value', (string) $v)) {
                $picked[$f['key']] = (string) $v;
            }
        }

        $result = $def->statement($shopIds, ['from' => $from, 'to' => $to, 'filters' => $picked], $request);
        $rows = collect($result['rows'])->values()->map(fn ($r, $i) => $r + ['_id' => 's'.$i])->all();
        $summary = $result['summary'] ?? [];
        $columns = collect($def->columns());

        if (in_array($request->query('export'), ['csv', 'xlsx'], true)) {
            $cols = $columns->reject(fn ($c) => in_array($c['type'], ['image', 'actions'], true))->values();
            $cell = fn ($v) => is_array($v) ? ($v['v'] ?? ($v['bn'] ?? ($v['emoji'] ?? ''))) : $v;
            $lines = [array_map(fn ($c) => $c['bn'], $cols->all())];
            foreach ($rows as $row) {
                $lines[] = $cols->map(fn ($c) => $cell($row[$c['key']] ?? ''))->all();
            }
            if ($summary) {
                $lines[] = $cols->map(fn ($c) => $cell($summary[$c['key']] ?? ''))->all();
            }

            return $this->download($def, $lines, (string) $request->query('export'));
        }

        $n = count($rows);

        return Inertia::render('App/Tables/Show', [
            'def' => [
                'key' => $def->key(), 'title' => $def->title(), 'description' => $def->description(),
                'columns' => $columns->map(fn ($c) => collect($c)->except('sort')->put('sortable', false)->all())->values(),
                'filters' => $filters, 'showsDate' => $def->showsDateFilter(), 'statement' => true, 'singleBranch' => $def->singleBranch(), 'note' => $def->note(), 'how' => $def->how(),
            ],
            'rows' => $rows,
            'meta' => ['page' => 1, 'per_page' => max($n, 1), 'total' => $n, 'last_page' => 1, 'from' => $n ? 1 : 0, 'to' => $n],
            'summary' => $summary,
            'state' => [
                'q' => '', 'from' => $def->showsDateFilter() ? $from : null, 'to' => $def->showsDateFilter() ? $to : null, 'sort' => '', 'dir' => 'desc', 'per_page' => 25,
                'filters' => collect($filters)->mapWithKeys(fn ($f) => [$f['key'] => (string) ($chosen[$f['key']] ?? ($f['default'] ?? ''))])->all(),
                'branch' => count($shopIds) > 1 ? 'all' : (string) $shopIds[0],
            ],
            'branchOptions' => $branches,
            'pageSizes' => self::PAGE_SIZES,
        ]);
    }

    private function allowed(TableDefinition $d, ?Shop $shop, $user): bool
    {
        if (! $shop || ! $user) {
            return false;
        }
        if ($d->ownerOnly() && $user->role !== 'owner') {
            return false;
        }
        if ($d->feature() && ! $shop->hasFeature($d->feature())) {
            return false;
        }
        if ($d->permission() && ! $user->hasPermission($d->permission())) {
            return false;
        }

        return true;
    }

    /** @return array{0: array<int>, 1: array<int,array{id:int,name:string}>} the shop ids to read, and the branches the person may choose between */
    private function branches(Request $request, Shop $shop, $user): array
    {
        $allowed = $user->role === 'owner' ? Tenancy::businessShopIds($shop->id) : [$shop->id];
        $list = Shop::withoutGlobalScopes()->whereIn('id', $allowed)->orderBy('id')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all();
        $branch = (string) $request->query('branch', (string) $shop->id);
        $ids = $branch === 'all' && count($allowed) > 1 ? $allowed : [in_array((int) $branch, $allowed, true) ? (int) $branch : $shop->id];

        return [$ids, count($allowed) > 1 ? $list : []];
    }

    private function export(TableDefinition $def, $q, array $shopIds, $columns, string $format, Request $request)
    {
        $cols = $columns->reject(fn ($c) => in_array($c['type'], ['image', 'actions'], true))->values();
        $cell = function ($v) {
            if (is_array($v)) {
                return $v['v'] ?? ($v['bn'] ?? ($v['emoji'] ?? ''));
            }

            return $v;
        };
        $lines = [array_map(fn ($c) => $c['bn'], $cols->all())];
        $count = 0;
        $q->chunk(1000, function ($records) use ($def, $shopIds, $cols, $cell, &$lines, &$count) {
            foreach ($def->rows($records, $shopIds) as $row) {
                $lines[] = $cols->map(fn ($c) => $cell($row[$c['key']] ?? ''))->all();
                if (++$count >= self::EXPORT_LIMIT) {
                    return false;
                }
            }
        });
        $summary = $def->summary(clone $q);
        if ($summary) {
            $lines[] = $cols->map(fn ($c) => $cell($summary[$c['key']] ?? ''))->all();
        }

        return $this->download($def, $lines, $format);
    }

    /** the file itself: Excel, or a UTF-8 CSV that opens with the Bengali text intact */
    private function download(TableDefinition $def, array $lines, string $format)
    {
        $name = $def->key().'-'.now()->format('Y-m-d');
        if ($format === 'xlsx') {
            return Excel::download(new ArrayExport($lines, mb_substr($def->title()['en'], 0, 28)), $name.'.xlsx');
        }

        $out = "\xEF\xBB\xBF"; // a UTF-8 byte-order mark so Excel opens the Bengali text correctly
        foreach ($lines as $l) {
            $out .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $l))."\r\n";
        }

        return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']);
    }
}
