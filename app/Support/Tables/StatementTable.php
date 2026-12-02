<?php

namespace App\Support\Tables;

use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A statement — profit & loss, balance sheet, a day-by-day or month-by-month summary — is a handful of COMPUTED lines, not a page of
 * records read from one query. It still lives in the same hub and the same screen (date range, branch, columns, CSV / Excel, print);
 * it just has no search, sorting or paging: every line is returned and shown.
 *
 * A line is an array keyed by column key plus optional presentation hints:
 *   '_id'     unique within the statement
 *   '_kind'   'head' (a section title), 'line' (default), 'sub' (a subtotal), 'total' (the bottom line)
 *   '_indent' 0 | 1 | 2 — how far the first column is pushed in
 */
abstract class StatementTable extends TableDefinition
{
    /**
     * @param  array<int>  $shopIds
     * @param  array{from:?string,to:?string,filters:array<string,string>}  $params
     * @return array{rows: array<int,array<string,mixed>>, summary?: array<string,mixed>}
     */
    abstract public function statement(array $shopIds, array $params, Request $request): array;

    public function isStatement(): bool
    {
        return true;
    }

    // ---- the paged-table contract a statement does not use

    public function query(array $shopIds, Request $request): Builder
    {
        return Shop::withoutGlobalScopes()->whereRaw('1 = 0');
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return [];
    }

    public function tieBreaker(Builder $q): ?string
    {
        return null;
    }

    /** the whole period or "as of today": a statement states the day range it was built for */
    protected function bounds(array $params): array
    {
        $to = $params['to'] ?: now()->toDateString();
        $from = $params['from'] ?: now()->startOfMonth()->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to];
    }

    /** percent of a base, one decimal, 0 when the base is 0 */
    protected function pct(float $part, float $base): float
    {
        return $base > 0 ? round($part / $base * 100, 1) : 0.0;
    }
}
