<?php

namespace App\Support\Shoe;

use App\Models\Shop;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * New Valance (shoe_quick) — the "available stock" page and its exports.
 *
 * The stock of this business is ONE pool (both counters sell from it), so the page reads the MAIN shop's rows — every counter's copy holds the same
 * figure. Everything is scoped to that one shop id; nothing here can see another business.
 *
 * Cost and its value are returned only when $withCost is true (the stock page requires the `accounts` grant for them) — when false the keys are absent,
 * not just hidden by the page, so they cannot leak through the props or an export.
 *
 * Values follow the StockValuation mirror formula for a shop without supplier lots: pieces on the shelf x the size's own cost, else the article's cost.
 * Pieces below zero (an oversell) are not an asset, so only stock above zero is valued.
 */
final class StockReport
{
    public const PER_PAGE = 20;

    /** sanitised filters */
    public static function filters(array $in): array
    {
        $status = (string) ($in['status'] ?? '');

        return [
            'q' => trim((string) ($in['q'] ?? '')),
            'category_id' => ! empty($in['category_id']) ? (int) $in['category_id'] : null,
            'color' => trim((string) ($in['color'] ?? '')),
            'size' => trim((string) ($in['size'] ?? '')),
            'status' => in_array($status, ['in', 'low', 'out'], true) ? $status : '',
        ];
    }

    /** the categories (with their sub-categories) a category filter should match */
    private static function categoryIds(int $rootId, int $categoryId): array
    {
        $ids = [$categoryId];
        foreach (DB::table('product_categories')->where('shop_id', $rootId)->where('parent_id', $categoryId)->pluck('id') as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /** product_variants v + products p, every row of the shop and all of its filters applied */
    private static function variantQuery(int $rootId, array $f): Builder
    {
        $q = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('v.shop_id', $rootId)->where('p.shop_id', $rootId)->whereNull('v.deleted_at')->whereNull('p.deleted_at');
        self::applyArticleFilters($q, $rootId, $f);
        if ($f['color'] !== '') {
            $q->whereRaw('LOWER(TRIM(v.color)) = ?', [mb_strtolower($f['color'])]);
        }
        if ($f['size'] !== '') {
            $q->whereRaw('LOWER(TRIM(v.size)) = ?', [mb_strtolower($f['size'])]);
        }
        if ($f['status'] === 'in') {
            $q->where('v.stock', '>', 0);
        } elseif ($f['status'] === 'out') {
            $q->where('v.stock', '<=', 0);
        } elseif ($f['status'] === 'low') {
            $q->where('v.stock', '>', 0)->whereRaw('v.stock <= COALESCE(v.reorder_point, p.reorder_point, 0)');
        }

        return $q;
    }

    /** the articles of the shop that have no colour x size rows at all (a plain article): their own stock is the figure */
    private static function plainQuery(int $rootId, array $f): Builder
    {
        $q = DB::table('products as p')->where('p.shop_id', $rootId)->whereNull('p.deleted_at')
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('product_variants as v0')->whereColumn('v0.product_id', 'p.id')->whereNull('v0.deleted_at'));
        self::applyArticleFilters($q, $rootId, $f);
        if ($f['color'] !== '' || $f['size'] !== '') {
            $q->whereRaw('1 = 0'); // a plain article has no colour or size to match
        }
        if ($f['status'] === 'in') {
            $q->where('p.stock', '>', 0);
        } elseif ($f['status'] === 'out') {
            $q->where('p.stock', '<=', 0);
        } elseif ($f['status'] === 'low') {
            $q->where('p.stock', '>', 0)->whereRaw('p.stock <= COALESCE(p.reorder_point, 0)');
        }

        return $q;
    }

    private static function applyArticleFilters(Builder $q, int $rootId, array $f): void
    {
        if ($f['category_id']) {
            $q->whereIn('p.category_id', self::categoryIds($rootId, $f['category_id']));
        }
        if ($f['q'] !== '' && \App\Support\ArticleSearch::on()) {
            $q->whereIn('p.id', \App\Support\ArticleSearch::ids([$rootId], $f['q']));
        } elseif ($f['q'] !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']).'%';
            $q->where(function ($w) use ($like) {
                $w->where('p.name', 'like', $like)->orWhere('p.barcode', 'like', $like)
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('product_variants as vq')->whereColumn('vq.product_id', 'p.id')->whereNull('vq.deleted_at')->where('vq.barcode', 'like', $like));
            });
        }
    }

    /** the figures over EVERYTHING the filter matches (not just the page): SQL aggregates, no row loading */
    public static function summary(Shop $root, array $f, bool $withCost): array
    {
        $vRow = self::variantQuery($root->id, $f)->selectRaw(
            'COUNT(DISTINCT p.id) as articles, '
            .'COALESCE(SUM(CASE WHEN v.stock > 0 THEN v.stock ELSE 0 END),0) as pairs, '
            .'COALESCE(SUM(CASE WHEN v.stock > 0 THEN v.stock * COALESCE(v.price, p.price, 0) ELSE 0 END),0) as retail, '
            .'COALESCE(SUM(CASE WHEN v.stock > 0 THEN v.stock * COALESCE(v.cost, p.cost, 0) ELSE 0 END),0) as cost'
        )->first();
        $pRow = self::plainQuery($root->id, $f)->selectRaw(
            'COUNT(*) as articles, '
            .'COALESCE(SUM(CASE WHEN p.stock > 0 THEN p.stock ELSE 0 END),0) as pairs, '
            .'COALESCE(SUM(CASE WHEN p.stock > 0 THEN p.stock * COALESCE(p.price, 0) ELSE 0 END),0) as retail, '
            .'COALESCE(SUM(CASE WHEN p.stock > 0 THEN p.stock * COALESCE(p.cost, 0) ELSE 0 END),0) as cost'
        )->first();

        $out = [
            'articles' => (int) $vRow->articles + (int) $pRow->articles,
            'pairs' => (int) round((float) $vRow->pairs + (float) $pRow->pairs),
            'retail_value' => round((float) $vRow->retail + (float) $pRow->retail, 2),
        ];
        if ($withCost) {
            $out['cost_value'] = round((float) $vRow->cost + (float) $pRow->cost, 2);
        }

        return $out;
    }

    /** ids of the articles the filter matches, name order */
    private static function articleIds(Shop $root, array $f): array
    {
        $ids = self::variantQuery($root->id, $f)->select('p.id as id')->union(self::plainQuery($root->id, $f)->select('p.id as id'))->pluck('id')->map(fn ($i) => (int) $i)->all();
        if (! $ids) {
            return [];
        }

        return DB::table('products')->whereIn('id', $ids)->orderBy('name')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * One page of articles, each with its colour x size grid.
     *
     * @return array{data: array<int,array<string,mixed>>, page:int, last_page:int, total:int}
     */
    public static function page(Shop $root, array $f, bool $withCost, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $ids = self::articleIds($root, $f);
        $total = count($ids);
        $last = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $last));
        $slice = array_slice($ids, ($page - 1) * $perPage, $perPage);

        return ['data' => self::articles($root, $f, $withCost, $slice), 'page' => $page, 'last_page' => $last, 'total' => $total];
    }

    /** every article the filter matches (the export) — capped so a runaway filter cannot exhaust memory */
    public static function all(Shop $root, array $f, bool $withCost, int $cap = 5000): array
    {
        return self::articles($root, $f, $withCost, array_slice(self::articleIds($root, $f), 0, $cap));
    }

    /** @param int[] $ids */
    private static function articles(Shop $root, array $f, bool $withCost, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $products = DB::table('products as p')->leftJoin('product_categories as c', 'c.id', '=', 'p.category_id')
            ->whereIn('p.id', $ids)->get(['p.id', 'p.name', 'p.price', 'p.cost', 'p.stock', 'p.barcode', 'c.name as category'])->keyBy('id');
        $variants = self::variantQuery($root->id, $f)->whereIn('p.id', $ids)
            ->orderBy('v.color')->orderBy('v.id')
            ->get(['v.id', 'v.product_id', 'v.color', 'v.size', 'v.barcode', 'v.stock', 'v.price', 'v.cost', 'p.price as pprice', 'p.cost as pcost'])
            ->groupBy('product_id');

        $out = [];
        foreach ($ids as $id) {
            $p = $products[$id] ?? null;
            if (! $p) {
                continue;
            }
            $cells = $variants->get($id, collect());
            $colors = [];
            $pairs = 0;
            $retail = 0.0;
            $costValue = 0.0;
            foreach ($cells as $v) {
                $stock = (int) round((float) $v->stock);
                $price = (float) ($v->price ?? $v->pprice);
                $cost = (float) ($v->cost ?? $v->pcost);
                $key = trim((string) $v->color) !== '' ? trim((string) $v->color) : '—';
                $colors[$key]['color'] = $key;
                $colors[$key]['sizes'][] = ['size' => (string) $v->size, 'stock' => $stock, 'barcode' => $v->barcode, 'price' => $price] + ($withCost ? ['cost' => $cost] : []);
                if ($stock > 0) {
                    $pairs += $stock;
                    $retail += $stock * $price;
                    $costValue += $stock * $cost;
                }
            }
            foreach ($colors as $k => $c) {
                usort($colors[$k]['sizes'], fn ($a, $b) => self::sizeOrder($a['size'], $b['size']));
                $colors[$k]['pairs'] = array_sum(array_map(fn ($s) => max(0, $s['stock']), $colors[$k]['sizes']));
            }
            if ($cells->isEmpty()) { // a plain article
                $stock = (int) round((float) $p->stock);
                $pairs = max(0, $stock);
                $retail = $pairs * (float) $p->price;
                $costValue = $pairs * (float) $p->cost;
            }
            $row = [
                'id' => (int) $id,
                'name' => $p->name,
                'category' => $p->category,
                'price' => (float) $p->price,
                'pairs' => $pairs,
                'retail_value' => round($retail, 2),
                'colors' => array_values($colors),
                'plain' => $cells->isEmpty(),
            ];
            if ($withCost) {
                $row['cost'] = (float) $p->cost;
                $row['cost_value'] = round($costValue, 2);
            }
            $out[] = $row;
        }

        return $out;
    }

    /** numeric sizes in numeric order (36 before 40), anything else alphabetically after them */
    public static function sizeOrder(string $a, string $b): int
    {
        $an = is_numeric($a);
        $bn = is_numeric($b);
        if ($an && $bn) {
            return (float) $a <=> (float) $b;
        }
        if ($an !== $bn) {
            return $an ? -1 : 1;
        }

        return strcmp($a, $b);
    }

    /** colours and sizes the shop has, for the filter chips */
    public static function facets(Shop $root): array
    {
        $rows = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('v.shop_id', $root->id)->where('p.shop_id', $root->id)->whereNull('v.deleted_at')->whereNull('p.deleted_at')
            ->distinct()->get(['v.color', 'v.size']);
        $colors = $rows->pluck('color')->map(fn ($c) => trim((string) $c))->filter()->unique(fn ($c) => mb_strtolower($c))->sort()->values()->all();
        $sizes = $rows->pluck('size')->map(fn ($s) => trim((string) $s))->filter()->unique(fn ($s) => mb_strtolower($s))->sort(fn ($a, $b) => self::sizeOrder($a, $b))->values()->all();
        $categories = DB::table('product_categories')->where('shop_id', $root->id)->orderBy('name')->get(['id', 'name', 'parent_id'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id ? (int) $c->parent_id : null])->all();

        return compact('colors', 'sizes', 'categories');
    }

    /**
     * Flat rows for the exports: one per colour x size (or per plain article).
     *
     * @return array<int,array<int,string|int|float>>
     */
    public static function exportRows(array $articles, bool $withCost): array
    {
        $rows = [];
        foreach ($articles as $a) {
            if ($a['plain']) {
                $rows[] = array_merge([$a['name'], $a['category'] ?? '', '', '', '', $a['pairs'], $a['price']], $withCost ? [$a['cost'] ?? 0, $a['cost_value'] ?? 0] : [], [$a['retail_value']]);

                continue;
            }
            foreach ($a['colors'] as $c) {
                foreach ($c['sizes'] as $s) {
                    $stock = max(0, $s['stock']);
                    $rows[] = array_merge(
                        [$a['name'], $a['category'] ?? '', $c['color'], $s['size'], (string) $s['barcode'], $s['stock'], $s['price']],
                        $withCost ? [$s['cost'], round($stock * $s['cost'], 2)] : [],
                        [round($stock * $s['price'], 2)],
                    );
                }
            }
        }

        return $rows;
    }

    public static function exportHeader(bool $withCost): array
    {
        return array_merge(['আর্টিকেল', 'ক্যাটাগরি', 'রং', 'সাইজ', 'বারকোড', 'জোড়া', 'বিক্রয় মূল্য'], $withCost ? ['ক্রয় মূল্য', 'ক্রয় মূল্যে মোট'] : [], ['বিক্রয় মূল্যে মোট']);
    }
}
