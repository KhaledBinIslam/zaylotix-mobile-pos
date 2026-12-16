<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Strict article search (feature `shoe_strict_search`, New Balance 2026-12-16). The owner's rule: searching an article shows that article; if there is
 * no such article the screen says so and shows nothing else — no typo matches, no sound-alikes, no "did you mean".
 *
 *   - an exact hit (the name, the number in it, or a barcode) -> only the exact hits ("L-104" never drags "L-1045" along);
 *   - otherwise what STARTS with the typed text (so the list works while typing "L-10");
 *   - otherwise nothing.
 *
 * Mirrors resources/js/support/strictArticleSearch.js — change both together.
 */
final class ArticleSearch
{
    public const FEATURE = 'shoe_strict_search';

    public static function on(): bool
    {
        return (bool) Tenancy::shop()?->hasFeature(self::FEATURE);
    }

    private static function norm(?string $text): string
    {
        $s = strtr((string) $text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        return trim(mb_strtolower(preg_replace('/\s+/u', ' ', $s)));
    }

    private static function compact(string $normalized): string
    {
        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $normalized);
    }

    /** 0 = exact, 1 = starts with it, null = not this article */
    public static function tier(string $query, array $names, array $barcodes): ?int
    {
        $q = self::norm($query);
        $cq = self::compact($q);
        if ($cq === '') {
            return null;
        }
        foreach ($barcodes as $code) {
            if ($code !== null && $code !== '' && self::norm((string) $code) === $q) {
                return 0;
            }
        }
        $digits = preg_match('/^\d+$/', $cq) === 1;
        $best = null;
        foreach ($names as $name) {
            $n = self::norm($name);
            if ($n === '') {
                continue;
            }
            $cn = self::compact($n);
            if ($cn === $cq) {
                return 0;
            }
            preg_match_all('/\d+/', $n, $m);
            if ($digits && in_array($cq, $m[0], true)) {
                return 0;
            }
            $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $n, -1, PREG_SPLIT_NO_EMPTY);
            $starts = str_starts_with($cn, $cq)
                || ($digits && collect($m[0])->contains(fn ($run) => str_starts_with((string) $run, $cq)))
                || collect($words)->contains(fn ($w) => str_starts_with($w, $cq));
            if ($starts) {
                $best = 1;
            }
        }

        return $best;
    }

    /**
     * The ids of the products in these shops that the query finds, by the rule above.
     *
     * @param  array<int>  $shopIds
     * @return array<int>
     */
    public static function ids(array $shopIds, string $query): array
    {
        $products = Product::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->whereNull('deleted_at')->get(['id', 'name', 'name_en', 'barcode']);
        $codes = ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->whereNull('deleted_at')
            ->whereNotNull('barcode')->get(['product_id', 'barcode'])->groupBy('product_id');

        return self::pick($products, $query, fn ($p) => [$p->barcode, ...($codes->get($p->id)?->pluck('barcode')->all() ?? [])])
            ->pluck('id')->all();
    }

    public static function pick(Collection $products, string $query, callable $barcodesOf): Collection
    {
        $tiers = $products->mapWithKeys(fn ($p) => [$p->id => self::tier($query, [$p->name, $p->name_en], $barcodesOf($p))]);
        $wanted = $tiers->contains(fn ($t) => $t === 0) ? 0 : 1;

        return $products->filter(fn ($p) => $tiers[$p->id] === $wanted)->values();
    }
}
