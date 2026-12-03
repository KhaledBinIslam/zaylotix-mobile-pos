<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The dishes a CUSTOMER sees — on the QR menu on their own phone and on the customer display facing them — in ONE shape, so the two
 * screens can never show different prices, sizes or "sold out". Explicit shop id throughout: the QR menu has no signed-in user.
 */
final class MenuBoardData
{
    /**
     * @param  bool  $strict  true (the QR menu): only dishes the owner shows in the catalog, never anything else.
     *                        false (the customer display): the same, but a restaurant that never ticked any dish shows all of them.
     * @return Collection<int,array<string,mixed>>
     */
    public static function items(int $shopId, bool $strict = true): Collection
    {
        $query = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereDoesntHave('variants');
        $listed = (clone $query)->where('show_in_catalog', true);
        if ($strict || (clone $listed)->exists()) {
            $query = $listed;
        }

        return $query->with('category:id,name,name_en,emoji')->orderBy('name')->get()->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'name_en' => $p->name_en,
            'emoji' => $p->emoji,
            'photo_url' => $p->photo_url,
            'price' => (float) ($p->discount_price ?? $p->price),
            'category' => $p->category?->name ?? 'অন্যান্য',
            'category_emoji' => $p->category?->emoji ?? '🍽',
            'sold_out' => self::soldOut($p),
            'description' => $p->description,
            'prep' => $p->prep_minutes,
            'variations' => $p->menu_variations ?? [],
            'addons' => $p->menu_addons ?? [],
        ])->values();
    }

    /** "sold out" the way every screen means it: a counted dish with none left, or a dish the owner switched off for today */
    public static function soldOut(Product $p): bool
    {
        if ($p->isStockTracked()) {
            return (float) $p->stock <= 0;
        }

        return $p->stock_mode === Product::STOCK_MODE_TOGGLE && ! $p->isMarkedAvailable();
    }

    /**
     * The dishes people really order: the best sellers of the last 30 days (real bills, voided ones left out) that can be ordered now.
     * Returned best first; empty when the restaurant has too little history for a ranking to mean anything.
     *
     * @param  Collection<int,array<string,mixed>>  $items
     * @return array<int,int>
     */
    public static function popularIds(int $shopId, Collection $items, int $limit = 6): array
    {
        $sold = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('i.shop_id', $shopId)->whereNull('s.voided_at')->where('s.counted_in_reports', 1)
            ->where('s.date', '>=', now()->subDays(29)->toDateString())->whereNotNull('i.product_id')
            ->selectRaw('i.product_id, SUM(i.qty) as q')->groupBy('i.product_id')->orderByDesc('q')->limit(30)->pluck('q', 'product_id');
        $orderable = $items->reject(fn ($i) => $i['sold_out'])->pluck('id')->flip();
        $ids = $sold->keys()->filter(fn ($id) => $orderable->has($id))->take($limit)->values()->all();

        return count($ids) >= 3 ? $ids : [];
    }
}
