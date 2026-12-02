<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Shop;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Support\IngredientConsumption;
use App\Support\MenuOptions;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Customer self-ordering by QR (restaurants). No login: the customer scans a table's QR (or the shop's QR and picks the
 * table), sees the menu, and sends the order. It lands on THAT table's open order — the very same order the cashier sees —
 * as lines marked source 'qr', and shows on the kitchen screen at once. The cashier bills it in cash as usual.
 *
 * Safety: only dishes the owner shows in the catalog can be ordered; the table is identified by an unguessable token, never
 * an id; quantities and line counts are capped; the route is rate-limited; every stock rule of the staff flow applies.
 */
class PublicMenuController extends Controller
{
    private function shopFor(string $slug): Shop
    {
        $shop = Shop::withoutGlobalScopes()->where('catalog_slug', $slug)->first();
        if (! $shop || ! $shop->hasFeature('restaurant_tables') || ! $shop->isActive()) {
            abort(404);
        }

        return $shop;
    }

    public function show(Request $request, string $slug)
    {
        $shop = $this->shopFor($slug);
        Tenancy::set($shop->id);
        try {
            $tables = RestaurantTable::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->get();
            foreach ($tables->whereNull('qr_token') as $t) {
                $t->update(['qr_token' => Str::lower(Str::random(12))]);
            }

            $products = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('show_in_catalog', true)
                ->whereDoesntHave('variants')->with('category:id,name,name_en,emoji')->orderBy('name')->get();

            return Inertia::render('Public/TableMenu', [
                'shop' => ['name' => $shop->name, 'logo_url' => $shop->logo_url, 'area' => $shop->area],
                'slug' => $slug,
                'tables' => $tables->map(fn ($t) => ['name' => $t->name, 'token' => $t->qr_token])->values(),
                'selected' => (string) $request->query('t', ''),
                'items' => $products->map(fn (Product $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'name_en' => $p->name_en,
                    'emoji' => $p->emoji,
                    'photo_url' => $p->photo_url,
                    'price' => (float) ($p->discount_price ?? $p->price),
                    'category' => $p->category?->name ?? 'অন্যান্য',
                    'category_emoji' => $p->category?->emoji ?? '🍽',
                    'sold_out' => $this->soldOut($p),
                    'description' => $p->description,
                    'prep' => $p->prep_minutes,
                    'variations' => $p->menu_variations ?? [],
                    'addons' => $p->menu_addons ?? [],
                ])->values(),
            ]);
        } finally {
            Tenancy::clear();
        }
    }

    public function order(Request $request, string $slug)
    {
        $shop = $this->shopFor($slug);
        $data = $request->validate([
            'table_token' => ['required', 'string', 'max:24'],
            'name' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.variation' => ['nullable', 'string', 'max:40'],
            'items.*.addons' => ['nullable', 'array', 'max:12'],
            'items.*.addons.*' => ['string', 'max:40'],
            'items.*.note' => ['nullable', 'string', 'max:200'],
        ]);

        Tenancy::set($shop->id);
        try {
            $result = DB::transaction(function () use ($shop, $data) {
                $table = RestaurantTable::withoutGlobalScopes()->where('shop_id', $shop->id)->where('qr_token', $data['table_token'])->lockForUpdate()->first();
                if (! $table) {
                    throw ValidationException::withMessages(['table_token' => 'টেবিলটি পাওয়া যায়নি — আবার QR স্ক্যান করুন।']);
                }

                $order = $table->status === 'occupied'
                    ? TableOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->where('restaurant_table_id', $table->id)->where('status', 'open')->lockForUpdate()->first()
                    : null;
                if (! $order) {
                    $order = TableOrder::create([
                        'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now(),
                        'order_source' => 'dine_in', 'waiter_name' => 'QR',
                    ]);
                    $table->update(['status' => 'occupied']);
                }
                if (! empty($data['name']) && ! $order->customer_name) {
                    $order->update(['customer_name' => $data['name']]);
                }
                if (! empty($data['note'])) {
                    $order->update(['kitchen_note' => trim(($order->kitchen_note ? $order->kitchen_note.' | ' : '').$data['note'])]);
                }

                // one line per distinct (dish, size, add-ons, note); the same choice sent twice is one line with the summed quantity
                $lines = [];
                foreach ($data['items'] as $row) {
                    $addons = collect($row['addons'] ?? [])->map(fn ($x) => trim((string) $x))->filter()->unique()->sort()->values()->all();
                    $key = $row['product_id'].'|'.mb_strtolower(trim((string) ($row['variation'] ?? ''))).'|'.mb_strtolower(implode(',', $addons)).'|'.mb_strtolower(trim((string) ($row['note'] ?? '')));
                    $lines[$key] ??= ['product_id' => (int) $row['product_id'], 'variation' => $row['variation'] ?? null, 'addons' => $addons, 'note' => filled($row['note'] ?? null) ? trim($row['note']) : null, 'qty' => 0];
                    $lines[$key]['qty'] += (int) $row['qty'];
                }
                $perProduct = collect($lines)->groupBy('product_id')->map(fn ($g) => (int) $g->sum('qty'))->sortKeys();
                $products = [];
                foreach ($perProduct as $productId => $qty) {
                    $product = Product::withoutGlobalScopes()->withCount('variants')->where('shop_id', $shop->id)->where('show_in_catalog', true)->whereKey($productId)->lockForUpdate()->first();
                    if (! $product || $product->variants_count > 0) {
                        throw ValidationException::withMessages(['items' => 'একটি আইটেম এখন অর্ডার করা যাচ্ছে না।']);
                    }
                    if ($qty > 20) {
                        throw ValidationException::withMessages(['items' => "{$product->name}: একবারে সর্বোচ্চ ২০টি।"]);
                    }
                    if ($product->isStockTracked()) {
                        if ($product->stock < $qty) {
                            throw ValidationException::withMessages(['items' => "{$product->name} এখন মাত্র {$product->stock}টি আছে।"]);
                        }
                        $product->applyStockDelta(-$qty);
                    } elseif ($product->stock_mode === Product::STOCK_MODE_TOGGLE && ! $product->isMarkedAvailable()) {
                        throw ValidationException::withMessages(['items' => "{$product->name} আজ শেষ।"]);
                    }
                    IngredientConsumption::apply($product, (float) $qty);
                    $products[$productId] = $product;
                }

                $count = 0;
                foreach ($lines as $line) {
                    $product = $products[$line['product_id']];
                    // the price comes from the dish's own definition, never from the request
                    $resolved = MenuOptions::resolve($product, $line['variation'], $line['addons']);
                    TableOrderItem::create([
                        'shop_id' => $shop->id, 'table_order_id' => $order->id, 'product_id' => $product->id,
                        'product_name' => $product->name, 'source' => 'qr', 'options' => $resolved['label'], 'note' => $line['note'], 'qty' => $line['qty'],
                        'price' => MenuOptions::hasOptions($product) ? $resolved['price'] : ($product->discount_price ?? $product->price), 'cost' => $product->cost,
                    ]);
                    $count += $line['qty'];
                }

                return ['table' => $table->name, 'count' => $count];
            });
        } finally {
            Tenancy::clear();
        }

        return response()->json(['ok' => true] + $result);
    }

    private function soldOut(Product $p): bool
    {
        if ($p->isStockTracked()) {
            return (float) $p->stock <= 0;
        }

        return $p->stock_mode === Product::STOCK_MODE_TOGGLE && ! $p->isMarkedAvailable();
    }
}
