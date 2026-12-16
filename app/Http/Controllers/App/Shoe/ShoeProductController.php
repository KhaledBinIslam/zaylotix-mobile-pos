<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\App\ProductVariantController;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\ShoeRestockLog;
use App\Models\Shop;
use App\Models\Supplier;
use App\Support\Activity;
use App\Support\ShopLock;
use App\Support\Shoe\ShoeProductService as Svc;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — "Add product" and fast restock on ONE screen. Reached only through routes/shoe/product.php (feature:shoe_quick + perm:stock).
 *
 * It adds no stock logic of its own: every pair goes through ProductVariantController::bulkStore — the same code the Stock page's size grid uses — so the
 * shared stock pool, barcodes (ZV{id}), the intake ledger, supplier payables and the branch mirror are exactly what they are everywhere else. This class only
 * (1) turns a "colour x size" chip selection into that grid, (2) remembers the last pattern per article, (3) keeps cost behind the `accounts` permission.
 */
class ShoeProductController extends Controller
{
    /** the Add product / Restock screen. ?product=ID opens it straight in restock mode for that article. */
    public function create(Request $request)
    {
        $shop = Tenancy::shop();
        $canCost = $this->canCost();

        $pre = null;
        if ($request->filled('product') && ($p = Product::find($request->integer('product')))) {
            $pre = $this->patternPayload($p);
        }

        $suppliers = $shop?->hasFeature('suppliers') ? Supplier::orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->all() : [];
        $lastSupplier = Svc::lastSupplierId();

        return Inertia::render('App/Shoe/AddProduct', [
            'colors' => Svc::colorChips($shop),
            'categories' => Svc::categories(),
            'suppliers' => $suppliers,
            'lastSupplierId' => collect($suppliers)->contains('id', $lastSupplier) ? $lastSupplier : null,
            'canCost' => $canCost,
            'recent' => $this->recent(),
            'pre' => $pre,
        ]);
    }

    /** feature shoe_article_prefix: "L-", "B-"… and the next free number for the category the owner just tapped. */
    public function nextName(Request $request)
    {
        abort_unless(Tenancy::shop()?->hasFeature('shoe_article_prefix'), 404);
        $category = ProductCategory::find($request->integer('category_id'));

        return response()->json(Svc::nextArticleName($category ? (string) ($category->name_en ?: $category->name) : ''));
    }

    /** type-ahead for the restock box: a name (or part of it) or a scanned barcode -> up to 8 articles. Empty -> the recent ones. */
    public function suggest(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['products' => $this->recent()]);
        }

        $found = collect();
        // a scan: a variant's own code, or the id-based ZV code of a sibling counter's copy
        $variant = ProductVariant::where('barcode', $q)->first();
        if ($variant) {
            $found->push(Product::find($variant->product_id));
        } elseif (preg_match('/^ZV(\d+)$/i', $q, $m)) {
            $other = ProductVariant::withoutGlobalScopes()->whereKey((int) $m[1])->whereIn('shop_id', Tenancy::businessShopIds())->first();
            $otherProduct = $other ? Product::withoutGlobalScopes()->find($other->product_id) : null;
            if ($otherProduct) {
                $found->push($this->mineFor($otherProduct));
            }
        }

        if ($found->filter()->isEmpty() && \App\Support\ArticleSearch::on()) {
            $found = Product::whereIn('id', \App\Support\ArticleSearch::ids([Tenancy::id()], $q))->orderBy('name')->limit(8)->get();
        } elseif ($found->filter()->isEmpty()) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $found = Product::where(fn ($w) => $w->where('name', 'like', $like)->orWhere('name_en', 'like', $like)->orWhere('barcode', 'like', $like))
                ->orderByRaw('name = ? desc', [$q])->orderBy('name')->limit(8)->get();
        }

        return response()->json(['products' => $found->filter()->map(fn ($p) => $this->card($p))->values()->all()]);
    }

    /** one article's colour x size grid with stock, its price, and the last restock pattern ("Same as last time"). */
    public function pattern(int $productId)
    {
        $product = Product::findOrFail($productId);
        $this->mine($product);

        return response()->json($this->patternPayload($product));
    }

    /** a NEW article with its first pairs. 422 {code:'exists'} when a product of that name is already there, so the screen can offer "restock it instead". */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'supplier_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', 'in:cash,bank,credit'],
            'cells' => ['required', 'array', 'min:1', 'max:600'],
            'cells.*.color' => ['nullable', 'string', 'max:50'],
            'cells.*.size' => ['nullable', 'string', 'max:50'],
            'cells.*.qty' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);
        $name = trim(preg_replace('/\s+/u', ' ', $data['name']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Name is required.')]);
        }
        $cells = $this->cleanCells($data['cells']);
        $categoryId = ! empty($data['category_id']) ? ProductCategory::find($data['category_id'])?->id : null;
        $supplierId = ! empty($data['supplier_id']) ? Supplier::find($data['supplier_id'])?->id : null;
        $cost = $this->canCost() ? (float) ($data['cost'] ?? 0) : 0.0;

        $result = DB::transaction(function () use ($request, $name, $categoryId, $supplierId, $cost, $data, $cells) {
            ShopLock::acquire();

            $dup = Product::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
            if ($dup) {
                return ['exists' => $dup];
            }

            $product = Product::create([
                'name' => $name,
                'name_en' => $name,
                'category_id' => $categoryId,
                'supplier_id' => $supplierId,
                'price' => $data['price'],
                'cost' => $cost,
                'stock' => 0,
            ]);
            $this->applyCells($request, $product, $cells, array_filter([
                'supplier_id' => $supplierId,
                'payment_method' => $supplierId ? ($data['payment_method'] ?? null) : null,
            ]));
            $this->remember($product, $cells, $supplierId);
            Activity::log('shoe.product.add', "New Valance: '{$name}' যোগ হয়েছে — ".Svc::describe($cells), $product, ['pairs' => array_sum(array_column($cells, 'stock'))]);

            return ['product' => $product];
        });

        if (isset($result['exists'])) {
            return response()->json(['code' => 'exists', 'message' => __('A product with this name already exists.'), 'product' => $this->card($result['exists'])], 422);
        }

        return response()->json($this->done($result['product'], $cells));
    }

    /** more pairs of an article that already exists (any counter: the pooled stock moves for all of them). Cost is only touched when it was changed AND the user may see cost. */
    public function restock(Request $request, int $productId)
    {
        $product = Product::findOrFail($productId);
        $this->mine($product);
        $data = $request->validate([
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'supplier_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', 'in:cash,bank,credit'],
            'cells' => ['required', 'array', 'min:1', 'max:600'],
            'cells.*.color' => ['nullable', 'string', 'max:50'],
            'cells.*.size' => ['nullable', 'string', 'max:50'],
            'cells.*.qty' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);
        $cells = $this->cleanCells($data['cells']);
        $supplierId = ! empty($data['supplier_id']) ? Supplier::find($data['supplier_id'])?->id : null;
        $extra = array_filter([
            'supplier_id' => $supplierId,
            'payment_method' => $supplierId ? ($data['payment_method'] ?? null) : null,
            // cost only when the user may see it AND typed/changed it; a blank leaves every variant's own cost exactly as it was
            'cost' => ($this->canCost() && isset($data['cost']) && (float) $data['cost'] > 0) ? (float) $data['cost'] : null,
        ], fn ($v) => $v !== null);

        DB::transaction(function () use ($request, $product, $cells, $extra, $supplierId, $data) {
            ShopLock::acquire();
            $this->applyCells($request, $product, $cells, $extra);
            if (isset($data['price']) && (float) $data['price'] > 0 && (float) $data['price'] !== (float) $product->price) {
                $product->update(['price' => $data['price']]);
            }
            $this->remember($product, $cells, $supplierId);
            Activity::log('shoe.product.restock', "New Valance: '{$product->name}' রিস্টক — ".Svc::describe($cells), $product, ['pairs' => array_sum(array_column($cells, 'stock'))]);
        });

        return response()->json($this->done($product->fresh(), $cells));
    }

    /** a new colour chip (kept in the business's colour list, so both counters and the head office show it) */
    public function addColor(Request $request)
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $request->validate(['name' => ['required', 'string', 'max:30']])['name']));
        $names = Svc::colorNames();
        if (! collect($names)->contains(fn ($n) => mb_strtolower($n) === mb_strtolower($name))) {
            $names[] = $name;
            $list = implode(', ', $names);
            foreach (Tenancy::businessShopIds() as $id) {
                Shop::withoutGlobalScopes()->whereKey($id)->update(['default_variant_colors' => $list]);
            }
            Tenancy::forgetShopCache();
            Activity::log('shoe.color.add', "New Valance: নতুন রং '{$name}' যোগ হয়েছে।");
        }

        return response()->json(['colors' => Svc::colorChips()]);
    }

    /** a new category chip */
    public function addCategory(Request $request)
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $request->validate(['name' => ['required', 'string', 'max:60']])['name']));
        $existing = ProductCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        $category = $existing ?? ProductCategory::create(['name' => $name, 'name_en' => $name]);
        if (! $existing) {
            Activity::log('shoe.category.add', "New Valance: নতুন ক্যাটেগরি '{$name}'।", $category);
        }

        return response()->json(['category' => ['id' => $category->id, 'name' => $category->name_en ?: $category->name], 'categories' => Svc::categories()]);
    }

    // ───────────────────────────── internals ─────────────────────────────

    private function canCost(): bool
    {
        return (bool) Auth::guard('web')->user()?->hasPermission('accounts');
    }

    /** the product must be this shop's own row (route binding is tenant-scoped already; this is the belt to that brace) */
    private function mine(Product $product): void
    {
        abort_unless((int) $product->shop_id === (int) Tenancy::id(), 404);
    }

    /** the active shop's copy of a sibling counter's article (linked through the master id), or the product itself when it already is ours */
    private function mineFor(Product $p): ?Product
    {
        if ((int) $p->shop_id === (int) Tenancy::id()) {
            return $p;
        }
        $masterId = $p->master_product_id ?: $p->id;

        return Product::where(fn ($w) => $w->where('master_product_id', $masterId)->orWhere('id', $masterId))->first();
    }

    /** the picker card: name, price, how many pairs, category — never cost */
    private function card(Product $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'price' => (float) $p->price,
            'stock' => (int) ProductVariant::where('product_id', $p->id)->sum('stock'),
            'category' => $p->category?->name_en ?: $p->category?->name,
        ];
    }

    /** the articles worked on lately (restock log first, then newest created), as picker cards */
    private function recent(): array
    {
        $ids = ShoeRestockLog::where('shop_id', Tenancy::id())->latest('id')->limit(40)->pluck('product_id')->unique()->take(8)->all();
        $rows = Product::with('category:id,name,name_en')->whereIn('id', $ids)->get()->keyBy('id');
        $cards = collect($ids)->map(fn ($id) => $rows->get($id))->filter();
        if ($cards->count() < 8) {
            $cards = $cards->merge(Product::with('category:id,name,name_en')->whereNotIn('id', $ids)->latest('id')->limit(8 - $cards->count())->get());
        }

        return $cards->map(fn ($p) => $this->card($p))->values()->all();
    }

    /** grid + last pattern, cost only for a user who may see it */
    private function patternPayload(Product $product): array
    {
        $out = Svc::patternOf($product, $this->canCost());
        $last = Svc::lastRestock($product);
        $out['last'] = $last ? ['pattern' => $last->pattern, 'supplier_id' => $last->supplier_id, 'pairs' => (int) $last->total_pairs, 'at' => $last->created_at?->toDateTimeString()] : null;

        return $out;
    }

    /**
     * the chip selection -> clean grid rows [{color,size,stock}], blanks trimmed, duplicate cells merged, zero quantities dropped
     *
     * @return list<array{color: ?string, size: ?string, stock: int}>
     */
    private function cleanCells(array $cells): array
    {
        $by = [];
        foreach ($cells as $c) {
            $color = trim((string) ($c['color'] ?? '')) ?: null;
            $size = trim((string) ($c['size'] ?? '')) ?: null;
            $qty = (int) ($c['qty'] ?? 0);
            if ($qty < 1 || ($color === null && $size === null)) {
                continue;
            }
            $key = ProductVariant::cellKey($color, $size);
            $by[$key] = ['color' => $color, 'size' => $size, 'stock' => ($by[$key]['stock'] ?? 0) + $qty];
        }
        if (! $by) {
            throw ValidationException::withMessages(['cells' => __('Pick at least one colour and size with a quantity.')]);
        }

        return array_values($by);
    }

    /**
     * hand the grid to the Stock page's own bulkStore. It answers with a redirect + flash; any error it flashed is turned into a 422 here (which, being
     * inside the caller's transaction, rolls the whole save back — a half-made article is never left behind).
     */
    private function applyCells(Request $request, Product $product, array $cells, array $extra): void
    {
        $sub = Request::create('/', 'POST', array_merge([
            'variants' => array_map(fn ($c) => ['size' => $c['size'], 'color' => $c['color'], 'stock' => $c['stock']], $cells),
        ], $extra));
        $sub->setUserResolver($request->getUserResolver());

        session()->forget(['errors', 'success']);
        app(ProductVariantController::class)->bulkStore($sub, $product);
        $bag = session('errors');
        $messages = $bag ? $bag->getBag('default')->all() : [];
        session()->forget(['errors', 'success']);

        if ($messages) {
            throw ValidationException::withMessages(['cells' => $messages]);
        }
    }

    /** the last-pattern memory ("Same as last time"): {color:{size:qty}} per article, per counter */
    private function remember(Product $product, array $cells, ?int $supplierId): void
    {
        $grid = [];
        foreach ($cells as $c) {
            $grid[(string) $c['color']][(string) $c['size']] = $c['stock'];
        }
        ShoeRestockLog::create([
            'shop_id' => Tenancy::id(),
            'product_id' => $product->id,
            'user_id' => Auth::guard('web')->id(),
            'supplier_id' => $supplierId,
            'pattern' => $grid,
            'total_pairs' => array_sum(array_column($cells, 'stock')),
        ]);
    }

    /** what the success card needs: the article, its pairs, and the label link that pre-ticks exactly the pairs just added */
    private function done(Product $product, array $cells): array
    {
        $variants = ProductVariant::where('product_id', $product->id)->get(['id', 'size', 'color'])
            ->keyBy(fn ($v) => ProductVariant::cellKey($v->color, $v->size));
        $qtyByVariant = [];
        foreach ($cells as $c) {
            $v = $variants->get(ProductVariant::cellKey($c['color'], $c['size']));
            if ($v) {
                $qtyByVariant[$v->id] = $c['stock'];
            }
        }

        return [
            'ok' => true,
            'product' => $this->card($product) + ['category_id' => $product->category_id],
            'pairs' => array_sum(array_column($cells, 'stock')),
            'cells' => $cells,
            'label_url' => Svc::labelUrl($qtyByVariant),
        ];
    }
}
