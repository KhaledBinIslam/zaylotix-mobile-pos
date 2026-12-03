<?php

namespace App\Support\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * One data table of the app (sales, purchases, expenses, ingredients, riders …), described once and rendered everywhere by the
 * same Vue component (DataTable.vue) through the same controller (DataTableController): search, date range, branch, filters,
 * sorting, pagination, page size, column visibility, CSV / Excel export and print all work the same for every table.
 *
 * A definition never paginates or exports by itself. It states: which query to run (tenant/branch scoped by the shop ids it is
 * handed), which columns exist (and which of them the database can sort), how to search, which filters exist, how to turn the
 * page's records into display rows, and the totals of the filtered set.
 *
 * Cells are scalars (text, numbers — money columns are raw numbers, the screen formats them as ৳) or
 * ['v' => scalar, 'badge' => 'green|amber|red|blue|gray', 'href' => url] for a status badge / a link.
 */
abstract class TableDefinition
{
    abstract public function key(): string;

    /** @return array{bn:string,en:string} */
    abstract public function title(): array;

    /** @return array{bn:string,en:string} */
    public function description(): array
    {
        return ['bn' => '', 'en' => ''];
    }

    /** sales | accounts | books | kitchen | purchase | people — where the hub lists it */
    abstract public function group(): string;

    /**
     * Column keys, labels and types. type: text | money | number | percent | date | badge | image. `sort` = the SQL expression the
     * database sorts by (omit for a computed column), `hidden` = off by default, `align` overrides the type's default.
     *
     * @return array<int,array<string,mixed>>
     */
    abstract public function columns(): array;

    /** a short note under the title saying how the figures are made — shown on screen and in print */
    public function note(): array
    {
        return ['bn' => '', 'en' => ''];
    }

    /** a how-to hint of this table's own (shown above it); null = the shared one for tables / statements */
    public function how(): ?array
    {
        return null;
    }

    /** computed lines (see StatementTable) rather than a page of records */
    public function isStatement(): bool
    {
        return false;
    }

    /** a table that only means something for ONE branch at a time (a balance sheet): "all branches" is not offered */
    public function singleBranch(): bool
    {
        return false;
    }

    /** only the shop owner may open it (pay figures) */
    public function ownerOnly(): bool
    {
        return false;
    }

    public function permission(): ?string
    {
        return null;
    }

    public function feature(): ?string
    {
        return null;
    }

    /** @param  array<int>  $shopIds  every shop the viewer chose (one branch, or the whole business) */
    abstract public function query(array $shopIds, Request $request): Builder;

    /** SQL expressions the search box matches with LIKE (override search() for anything cleverer) */
    public function searchable(): array
    {
        return [];
    }

    public function search(Builder $q, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $cols = $this->searchable();
        if (! $cols) {
            return;
        }
        $q->where(function ($w) use ($cols, $like) {
            foreach ($cols as $c) {
                $w->orWhereRaw("{$c} LIKE ?", [$like]);
            }
        });
    }

    /** the column the date range applies to (a SQL expression), null = the table has no date filter */
    public function dateColumn(): ?string
    {
        return null;
    }

    /** does the screen offer the date range? (a table may use the range inside its own columns, e.g. stock purchased in the period) */
    public function showsDateFilter(): bool
    {
        return $this->dateColumn() !== null;
    }

    /** the effective [from, to] (Y-m-d or null) — what was asked, else the default window */
    public function range(Request $request): array
    {
        $from = $request->query('from') ?: null;
        $to = $request->query('to') ?: null;
        if (! $from && ! $to && $this->defaultDays()) {
            $from = now()->subDays($this->defaultDays())->toDateString();
            $to = now()->toDateString();
        }

        return [$from, $to];
    }

    /** days back the date range starts at when the person did not choose one (null = no default range) */
    public function defaultDays(): ?int
    {
        return null;
    }

    /**
     * @param  array<int>  $shopIds
     * @return array<int,array{key:string,bn:string,en:string,options:array<int,array{value:string,bn:string,en:string}>}>
     */
    public function filters(array $shopIds): array
    {
        return [];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
    }

    /** [sort key, direction] when nothing is chosen */
    public function defaultSort(): array
    {
        return ['date', 'desc'];
    }

    /** a column that keeps paging stable when sort values repeat; null for a grouped table (it has no single id) */
    public function tieBreaker(Builder $q): ?string
    {
        return $q->getModel()->qualifyColumn($q->getModel()->getKeyName());
    }

    /**
     * Display rows for the records of ONE page (so per-row extras — item lists, payments — cost one query per page, not per row).
     *
     * @param  Collection<int,mixed>  $records
     * @param  array<int>  $shopIds
     * @return array<int,array<string,mixed>>  keyed by column key; optional '_details' => [['name','qty','price','total'],…]
     */
    abstract public function rows(Collection $records, array $shopIds): array;

    /**
     * Totals of the WHOLE filtered set (not just the page) keyed by column key; the screen shows them in a highlighted row.
     *
     * @return array<string,mixed>
     */
    public function summary(Builder $filtered): array
    {
        return [];
    }

    /** one aggregate query over the filtered set, without the select list, ordering or paging of the table query */
    protected function aggregate(Builder $filtered, array $expressions): object
    {
        $base = $filtered->toBase();
        $clean = $base->cloneWithout(['columns', 'orders', 'limit', 'offset', 'groups', 'havings'])->cloneWithoutBindings(['select', 'order', 'having']);

        return $clean->selectRaw(implode(', ', $expressions))->first() ?? (object) [];
    }
}
