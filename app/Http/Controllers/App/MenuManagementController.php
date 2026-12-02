<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Menu management for a restaurant: the dishes as food cards (photo, price, preparation time, kitchen station, availability,
 * size variations and add-ons with their own prices, and the cost of the dish's recipe) instead of a stock list. Dishes are
 * ordinary products underneath, so billing, reports, the QR menu and the kitchen all keep working on the same rows.
 */
class MenuManagementController extends Controller
{
    private const SECTIONS = ['kitchen', 'bar', 'bakery'];

    public function index(Request $request)
    {
        $recipe = DB::table('product_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->where('r.shop_id', Tenancy::id())->groupBy('r.product_id')
            ->selectRaw('r.product_id, count(*) as line_count, sum(r.qty_per_unit * i.cost) as cost')->get()->keyBy('product_id');

        $items = Product::with('category:id,name,emoji')->whereDoesntHave('variants')->orderBy('name')->get()->map(function (Product $p) use ($recipe) {
            $r = $recipe->get($p->id);

            return [
                'id' => $p->id, 'name' => $p->name, 'name_en' => $p->name_en, 'emoji' => $p->emoji, 'photo_url' => $p->photo_url,
                'category_id' => $p->category_id, 'category' => $p->category?->name, 'price' => (float) $p->price,
                'description' => $p->description, 'prep_minutes' => $p->prep_minutes, 'section' => $p->kitchen_section ?: 'kitchen',
                'available' => $this->available($p), 'tracked' => $p->isStockTracked(),
                'recipe_lines' => (int) ($r->line_count ?? 0), 'recipe_cost' => $r ? round((float) $r->cost, 2) : null,
                'variations' => $p->menu_variations ?? [], 'addons' => $p->menu_addons ?? [],
            ];
        })->values();

        return Inertia::render('App/Restaurant/Menu', [
            'items' => $items,
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name', 'emoji']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        if (Product::whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->exists()) {
            throw ValidationException::withMessages(['name' => 'এই নামে একটি খাবার আগে থেকেই আছে।']);
        }

        $product = DB::transaction(function () use ($request, $data) {
            $p = Product::create(array_merge($this->fields($data), [
                'shop_id' => Tenancy::id(), 'cost' => 0, 'stock' => 1, 'stock_mode' => Product::STOCK_MODE_TOGGLE, 'show_in_catalog' => true,
                'photo_path' => $request->hasFile('photo') ? $request->file('photo')->store('product-photos', 'public') : null,
            ]));
            if (($data['available'] ?? true) === false) {
                $p->forceFill(['stock' => 0])->save();
            }

            return $p;
        });

        return back()->with('success', "{$product->name} মেনুতে যোগ হয়েছে।");
    }

    public function update(Request $request, Product $product)
    {
        $data = $this->validated($request, $product);
        if (Product::whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->where('id', '<>', $product->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'এই নামে আরেকটি খাবার আছে।']);
        }

        DB::transaction(function () use ($request, $product, $data) {
            $fields = $this->fields($data);
            if ($request->hasFile('photo') || $request->boolean('remove_photo')) {
                if ($product->photo_path) {
                    Storage::disk('public')->delete($product->photo_path);
                }
                $fields['photo_path'] = $request->hasFile('photo') ? $request->file('photo')->store('product-photos', 'public') : null;
            }
            $product->update($fields);
        });

        return back()->with('success', 'খাবার আপডেট হয়েছে।');
    }

    public function availability(Request $request, Product $product)
    {
        $data = $request->validate(['available' => ['required', 'boolean']]);
        if ($product->isStockTracked()) {
            throw ValidationException::withMessages(['available' => 'এই আইটেমের স্টক গণনা হয় — স্টক পাতা থেকে বদলান।']);
        }
        // a dish with no count is switched on/off with the "available today" flag (toggle mode: stock 1 = available, 0 = sold out)
        $product->update(['stock_mode' => Product::STOCK_MODE_TOGGLE, 'stock' => $data['available'] ? 1 : 0]);

        return back()->with('success', $data['available'] ? "{$product->name} আছে।" : "{$product->name} আজ শেষ।");
    }

    private function available(Product $p): bool
    {
        return match ($p->stock_mode) {
            Product::STOCK_MODE_TRACKED => (float) $p->stock > 0,
            Product::STOCK_MODE_TOGGLE => $p->isMarkedAvailable(),
            default => true,
        };
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        // multipart forms send arrays as JSON text; accept both
        foreach (['variations', 'addons'] as $k) {
            if (is_string($request->input($k))) {
                $request->merge([$k => json_decode($request->input($k), true) ?: []]);
            }
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_en' => ['nullable', 'string', 'max:120'],
            'emoji' => ['nullable', 'string', 'max:8'],
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('shop_id', Tenancy::id())],
            'price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'description' => ['nullable', 'string', 'max:500'],
            'prep_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'kitchen_section' => ['required', Rule::in(self::SECTIONS)],
            'available' => ['sometimes', 'boolean'],
            'variations' => ['nullable', 'array', 'max:8'],
            'variations.*.name' => ['required', 'string', 'max:30'],
            'variations.*.price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'addons' => ['nullable', 'array', 'max:12'],
            'addons.*.name' => ['required', 'string', 'max:30'],
            'addons.*.price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'photo' => ['nullable', 'image', 'max:4096'],
        ]);
        foreach (['variations', 'addons'] as $k) {
            $names = collect($data[$k] ?? [])->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)));
            if ($names->count() !== $names->unique()->count()) {
                throw ValidationException::withMessages([$k => 'একই নাম দুইবার দেওয়া যাবে না।']);
            }
        }

        return $data;
    }

    private function fields(array $data): array
    {
        $clean = fn (?array $rows) => collect($rows ?? [])->map(fn ($r) => ['name' => trim($r['name']), 'price' => round((float) $r['price'], 2)])->values()->all();

        return [
            'name' => trim($data['name']), 'name_en' => $data['name_en'] ?? null, 'emoji' => ($data['emoji'] ?? null) ?: '🍽', 'category_id' => $data['category_id'] ?? null,
            'price' => $data['price'], 'description' => $data['description'] ?? null, 'prep_minutes' => $data['prep_minutes'] ?? null,
            'kitchen_section' => $data['kitchen_section'],
            'menu_variations' => $clean($data['variations'] ?? []) ?: null, 'menu_addons' => $clean($data['addons'] ?? []) ?: null,
        ];
    }
}
