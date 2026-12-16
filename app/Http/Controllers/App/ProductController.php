<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreProductRequest;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\ProductPriceTier;
use App\Models\Unit;
use App\Support\CatalogSync;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProductController extends Controller
{
    /**
     * Lightweight name/barcode lookup, same shape as
     * CustomerController::search() — used by the offline-sync resolution
     * sheet (AppLayout.vue) to let the cashier match a stuck cart line to
     * an existing product when its original id can't be resolved
     * (see docs/FIX_PLAN.md). AppLayout doesn't have the full products
     * list Pos/Index.vue loads, so this is its own small endpoint rather
     * than reusing that page's props.
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $found = \App\Support\ArticleSearch::on()
            ? Product::whereIn('id', \App\Support\ArticleSearch::ids([Tenancy::id()], $q))->orderBy('name')->limit(8)->get()
            : \App\Support\ProductSearch::run(Product::query(), $q, 8);
        $products = $found
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'barcode' => $p->barcode, 'price' => $p->price, 'stock' => $p->stock]);

        return response()->json(['results' => $products]);
    }

    public function index(Request $request)
    {
        $with = ['category', 'unit', 'productUnits.unit', 'variants'];
        if (Tenancy::shop()?->hasFeature('brands')) {
            // Phase 4 — brand + supplier names for the list's Nil-or-name line
            $with[] = 'brand:id,name';
            $with[] = 'supplier:id,name';
            $with[] = 'variants.brand:id,name';
        }
        if (Tenancy::shop()?->hasFeature('batch_tracking')) {
            $with[] = 'nearestBatch';
        }
        if (Tenancy::shop()?->hasFeature('source_lines')) {
            // Part 1 — each variant's (and a plain product's own)
            // supplier/brand lots, for the edit sheet's "sources" section
            $with['variants.sources'] = fn ($q) => $q->with(['supplier:id,name', 'brand:id,name']);
            $with['sources'] = fn ($q) => $q->with(['supplier:id,name', 'brand:id,name']);
        }
        if (Tenancy::shop()?->hasFeature('wholesale_tiers')) {
            $with[] = 'priceTiers';
        }

        $q = trim((string) $request->get('q', ''));
        $categoryId = $request->get('category_id');
        $company = $request->get('company');
        $genericName = $request->get('generic_name');
        $supplierId = $request->get('supplier_id');
        // 'low' / 'out' — reported: Home's own low-stock/out-of-stock tiles
        // showed a number but tapping did nothing. Same thresholds as the
        // $stats calculation below (and Home's own), so the filtered list
        // here always matches whatever count sent someone to it.
        $stockStatus = $request->get('stock_status');

        // paginated — an unbounded ->get() here was a real scale risk for a
        // pharmacy/supershop with a large catalog (every product's full
        // relation tree shipped to the browser on every page load,
        // regardless of how much of it was ever scrolled to). Search/filter
        // still run server-side against the whole table, only the *rendered
        // page* is capped, so finding a specific product by name/barcode
        // still searches everything, not just the current page.
        $base = Product::with($with)
            // a parent category's filter includes its sub-categories —
            // "show me shoes" means every kind of shoe (SEAMAN Phase 2).
            // For every shop without children the id list is just [id],
            // byte-identical to the old where('category_id', =)
            ->when($categoryId, fn ($query) => $query->whereIn('category_id', ProductCategory::idsIncludingChildren((int) $categoryId)))
            ->when($company, fn ($query) => $query->where('company', $company))
            ->when($genericName, fn ($query) => $query->where('generic_name', $genericName))
            ->when($stockStatus === 'low', fn ($query) => $query->lowStock())
            ->when($stockStatus === 'out', fn ($query) => $query->outOfStock())
            // Khaled live: "ekhon sob Bulu dekhacche" — the list only ever
            // filtered/showed a product's single default supplier_id, which
            // stays stuck at whoever set it first even once Part 1 lines let
            // a product carry several real suppliers. A source_lines shop
            // matches on the LINES (any variant's or the product's own);
            // supplier_id stays the whole story for a shop without the
            // feature, same as every filter here did before this.
            ->when($supplierId, fn ($query) => Tenancy::shop()?->hasFeature('source_lines')
                ? $query->where(fn ($sq) => $sq->where('supplier_id', $supplierId)
                    ->orWhereHas('sources', fn ($lq) => $lq->where('supplier_id', $supplierId))
                    ->orWhereHas('variants.sources', fn ($lq) => $lq->where('supplier_id', $supplierId)))
                : $query->where('supplier_id', $supplierId))
            ->orderByDesc('id');

        if ($q !== '') {
            // ধাপ ২ (docs/FIX_PLAN.md) — same normalized/ranked/fuzzy
            // search as POS, via the shared ProductSearch helper. A search
            // result is shown as one unpaginated list (capped at 200,
            // generous for "find a specific product") rather than forced
            // through the normal 30-per-page browsing pagination — a
            // cashier/stock-keeper searching wants every match visible,
            // not page 2 of a filtered list. Clearing the search returns
            // to the normal paginated browse below, byte-identical to before.
            $matches = \App\Support\ArticleSearch::on()
                ? (clone $base)->whereIn('id', \App\Support\ArticleSearch::ids([Tenancy::id()], $q))->limit(200)->get()
                : \App\Support\ProductSearch::run($base, $q, 200);
            $products = new \Illuminate\Pagination\LengthAwarePaginator(
                $matches, $matches->count(), max($matches->count(), 1), 1,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            $products = $base->paginate(30)->withQueryString();
        }

        // computed against the WHOLE catalog, independent of the current
        // page/search/filter — these are dashboard-style totals, not a
        // summary of whatever 30 rows happen to be showing right now
        // 'untracked'/'toggle' restaurant items (see Product::STOCK_MODE_*)
        // are excluded from both tiles below — badge()'s own per-row
        // display already special-cases them on the frontend, but these
        // dashboard totals need the same exclusion or every always-available
        // dish would inflate "out of stock" by sitting at stock=0 forever
        $stats = [
            'total' => Product::count(),
            'low_stock' => Product::lowStock()->count(),
            'out_of_stock' => Product::outOfStock()->count(),
            'expiring_soon' => Tenancy::shop()?->hasFeature('batch_tracking')
                ? ProductBatch::available()->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', now()->addDays(60))->distinct('product_id')->count('product_id')
                : 0,
            'category_counts' => Product::whereNotNull('category_id')->selectRaw('category_id, count(*) as c')->groupBy('category_id')->pluck('c', 'category_id'),
        ];

        return Inertia::render('App/Stock/Index', [
            'products' => $products,
            'categories' => ProductCategory::orderBy('name')->get(), // parent_id + size_set_id ride along for chips and grid prefill
            // Phase 3 — grid prefill: empty everywhere but SEAMAN today
            'sizeSets' => \App\Models\SizeSet::orderBy('name')->get(['id', 'name', 'sizes']),
            // Phase 4 — the product form's brand picker; null (not even an
            // empty array) for shops without the feature, so the field
            // never renders there
            'brands' => Tenancy::shop()?->hasFeature('brands')
                ? \App\Models\Brand::orderBy('name')->get(['id', 'name'])
                : null,
            // Phase 6B — supplier pickers on stock-in and the opening-stock
            // grid; same null-means-hidden contract as brands above.
            // pickerList() carries each supplier's usage count too — see
            // Supplier::pickerList()'s own docblock (the Sujon/Sujon 3rd
            // party mix-up this fixes).
            'suppliers' => Tenancy::shop()?->hasFeature('suppliers')
                ? \App\Models\Supplier::pickerList()
                : null,
            'units' => Unit::orderBy('name')->get(),
            // Khaled live: "color size eshb add kora aro easy koro ekbar
            // korle pore jate use kora jai" — every colour/size typed
            // once anywhere in this shop becomes a suggestion everywhere
            // else, so a cashier re-adding "Navy Blue" sees it offered
            // instead of retyping it (and risking the exact typo that
            // caused INV-1001's twin-variant bug in the first place).
            // Derived live from what's actually on variants — no
            // separate table to keep in sync, never goes stale.
            'knownColors' => \App\Models\ProductVariant::whereNotNull('color')->where('color', '!=', '')
                ->distinct()->orderBy('color')->pluck('color'),
            'knownSizes' => \App\Models\ProductVariant::whereNotNull('size')->where('size', '!=', '')
                ->distinct()->orderBy('size')->pluck('size'),
            'stats' => $stats,
            'q' => $q,
            'categoryId' => $categoryId,
            'company' => $company,
            'genericName' => $genericName,
            'stockStatus' => $stockStatus,
            'supplierId' => $supplierId,
            // distinct, non-null values only — feeds the company/generic
            // filter dropdowns; a shop that's never used either field just
            // gets an empty list and the dropdown quietly doesn't show
            'companies' => Product::whereNotNull('company')->distinct()->orderBy('company')->pluck('company'),
            'genericNames' => Product::whereNotNull('generic_name')->distinct()->orderBy('generic_name')->pluck('generic_name'),
            // adding a size to an article from here has to offer the same
            // price boxes the article form offered when it was created —
            // one pair, or one pair per size group
            'sizeGroupCategoryCodes' => Tenancy::shop()?->sizeGroupCategoryCodes() ?? [],
            'kidsShoeSizeGroups' => Tenancy::shop()?->kidsShoeSizeGroups() ?? [],
        ]);
    }

    public function store(StoreProductRequest $request)
    {
        $data = $request->validated();

        // Same qty-must-match-count contract as stockIn() below — a
        // brand-new serial-tracked product born WITH stock is "receiving"
        // those units exactly the same way a later stock-in does.
        $imeis = \App\Support\SerialStock::parseList($data['imeis'] ?? null);
        if ($imeis && ($data['track_serial'] ?? false)) {
            $qty = (int) ($data['stock'] ?? 0);
            if (count($imeis) !== $qty) {
                return back()->withErrors(['imeis' => 'IMEI সংখ্যা ('.count($imeis).") স্টকের পরিমাণের ({$qty}) সাথে মিলছে না।"])->withInput();
            }
        }

        // D8/D9: refuse an IMEI list that cannot be registered BEFORE the product is created, so a refused list never
        // leaves a product without its serials behind (SerialStock::receive re-checks under lock afterwards)
        if ($imeis && ($data['track_serial'] ?? false) && Tenancy::shop()?->hasFeature('serial_tracking')) {
            \App\Support\SerialStock::assertReceivable($imeis, null, (int) Tenancy::id());
        }

        [$categoryId, $unitId] = DB::transaction(function () use ($data) {
            $categoryId = $data['category_id'] ?? null;
            if (! $categoryId && ! empty($data['new_category_name'])) {
                $categoryId = ProductCategory::create([
                    'shop_id' => Tenancy::id(),
                    'name' => $data['new_category_name'],
                    'name_en' => $data['new_category_name'],
                    'emoji' => '📦',
                ])->id;
            }

            $unitId = $data['unit_id'] ?? null;
            if (! $unitId && ! empty($data['new_unit_name'])) {
                $unitId = Unit::create([
                    'shop_id' => Tenancy::id(),
                    'name' => $data['new_unit_name'],
                    'name_en' => $data['new_unit_name'],
                    'code' => null,
                ])->id;
            }

            return [$categoryId, $unitId];
        });

        $product = Product::create([
            'name' => $data['name'],
            'name_en' => $data['name_en'] ?? $data['name'],
            'generic_name' => $data['generic_name'] ?? null,
            'company' => $data['company'] ?? null,
            'shelf_location' => $data['shelf_location'] ?? null,
            'requires_prescription' => $data['requires_prescription'] ?? false,
            'emoji' => $data['emoji'] ?? '📦',
            'photo_path' => $request->hasFile('photo') ? $request->file('photo')->store('product-photos', 'public') : null,
            'category_id' => $categoryId,
            'unit_id' => $unitId,
            'barcode' => $data['barcode'] ?? null,
            'sold_by_weight' => $data['sold_by_weight'] ?? false,
            'weight_unit' => ($data['sold_by_weight'] ?? false) ? $data['weight_unit'] : null,
            'track_serial' => $data['track_serial'] ?? false,
            'cost' => $data['cost'],
            'price' => $data['price'],
            'wholesale_price' => $data['wholesale_price'] ?? null,
            'wholesale_moq' => $data['wholesale_moq'] ?? null,
            'discount_price' => $data['discount_price'] ?? null,
            'rental_mode' => $data['rental_mode'] ?? 'sell_only',
            'rent_price' => $data['rent_price'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'batch_no' => $data['batch_no'] ?? null,
            'size' => $data['size'] ?? null,
            'color' => $data['color'] ?? null,
            'imei' => $data['imei'] ?? null,
            'reorder_point' => $data['reorder_point'] ?? null,
            ...$this->resolveStock($data),
            // gated: a shop without variant_options keeps null labels, so
            // its UI goes on saying রং/সাইজ everywhere exactly as today
            ...(\App\Support\Tenancy::shop()?->hasFeature('variant_options') ? [
                'option1_label' => $data['option1_label'] ?? null,
                'option2_label' => $data['option2_label'] ?? null,
            ] : []),
            ...$this->brandField($data),
            ...$this->supplierField($data),
            ...(array_key_exists('internal_note', $data) ? ['internal_note' => ($data['internal_note'] ?? null) ?: null] : []),
        ]);

        $this->syncPriceTiers($product, $data['price_tiers'] ?? []);
        $this->syncToBranchesIfSharedCatalog($product);

        // a brand-new product that arrives WITH stock is goods walking in
        // the door, same as any stock-in — the intake ledger counts it
        if ((float) $product->stock > 0) {
            // a line-tracked shop files it under the default supplier
            // picked on the form (or Nil) — otherwise a product born with
            // stock starts life as "untracked" and has to be claimed by
            // hand later, which is exactly the hole Khaled kept falling in
            if (\App\Support\Tenancy::shop()?->hasFeature('source_lines') && ! $product->sold_by_weight) {
                \App\Models\ProductSource::upsertLine(
                    \App\Support\Tenancy::id(), $product->id, null,
                    $product->supplier_id, $product->brand_id ?? null,
                    (float) $product->stock, (float) $data['cost'],
                    (float) $data['price'], (float) $data['price']
                );
            }
            \App\Support\IntakeLedger::record($product, null, (float) $product->stock, (float) $data['cost'], 'product_create');
        }

        if ($imeis && $product->track_serial && \App\Support\Tenancy::shop()?->hasFeature('serial_tracking')) {
            \App\Support\SerialStock::receive($product, $imeis, $data['warranty_expiry'] ?? null, $data['cost'] ?? null);
        }

        return back()->with('success', "{$product->name} added.");
    }

    public function update(StoreProductRequest $request, Product $product)
    {
        $this->authorize('update', $product);

        $data = $request->validated();

        // mirrors the guards in ProductVariantController/ProductUnitController
        // — a weighed product's fractional stock and a variant/pack-size's
        // whole-unit stock math can't both claim to describe the same product
        if (($data['sold_by_weight'] ?? false) && ($product->variants()->exists() || $product->productUnits()->exists())) {
            return back()->withErrors(['sold_by_weight' => "{$product->name}-এ ইতিমধ্যে ভ্যারিয়েন্ট/প্যাক সাইজ আছে — একসাথে ওজন-ভিত্তিক বিক্রি চালু করা যাবে না।"]);
        }

        [$categoryId, $unitId] = DB::transaction(function () use ($data) {
            $categoryId = $data['category_id'] ?? null;
            if (! $categoryId && ! empty($data['new_category_name'])) {
                $categoryId = ProductCategory::create([
                    'shop_id' => Tenancy::id(),
                    'name' => $data['new_category_name'],
                    'name_en' => $data['new_category_name'],
                    'emoji' => '📦',
                ])->id;
            }

            $unitId = $data['unit_id'] ?? null;
            if (! $unitId && ! empty($data['new_unit_name'])) {
                $unitId = Unit::create([
                    'shop_id' => Tenancy::id(),
                    'name' => $data['new_unit_name'],
                    'name_en' => $data['new_unit_name'],
                    'code' => null,
                ])->id;
            }

            return [$categoryId, $unitId];
        });

        $fields = [
            'name' => $data['name'],
            'name_en' => $data['name_en'] ?? $data['name'],
            'generic_name' => $data['generic_name'] ?? null,
            'company' => $data['company'] ?? null,
            'shelf_location' => $data['shelf_location'] ?? null,
            'requires_prescription' => $data['requires_prescription'] ?? false,
            'emoji' => $data['emoji'] ?? $product->emoji,
            'category_id' => $categoryId,
            'unit_id' => $unitId,
            'barcode' => $data['barcode'] ?? null,
            'sold_by_weight' => $data['sold_by_weight'] ?? false,
            'weight_unit' => ($data['sold_by_weight'] ?? false) ? $data['weight_unit'] : null,
            'track_serial' => $data['track_serial'] ?? false,
            'cost' => $data['cost'],
            'price' => $data['price'],
            'wholesale_price' => $data['wholesale_price'] ?? null,
            'wholesale_moq' => $data['wholesale_moq'] ?? null,
            'discount_price' => $data['discount_price'] ?? null,
            'rental_mode' => $data['rental_mode'] ?? 'sell_only',
            'rent_price' => $data['rent_price'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'batch_no' => $data['batch_no'] ?? null,
            'size' => $data['size'] ?? null,
            'color' => $data['color'] ?? null,
            'imei' => $data['imei'] ?? null,
            'reorder_point' => $data['reorder_point'] ?? null,
            ...$this->resolveStock($data),
            // same gate as store(): label columns stay untouched for every
            // shop without variant_options
            ...(\App\Support\Tenancy::shop()?->hasFeature('variant_options') ? [
                'option1_label' => $data['option1_label'] ?? null,
                'option2_label' => $data['option2_label'] ?? null,
            ] : []),
            ...$this->brandField($data),
            ...$this->supplierField($data),
            ...(array_key_exists('internal_note', $data) ? ['internal_note' => ($data['internal_note'] ?? null) ?: null] : []),
        ];

        // for a variant product, `stock` is a live-maintained sum of
        // variants.stock (kept in sync by ProductVariantController) — the
        // edit form only ever shows that same total back, so writing it
        // here verbatim is harmless today, but never let this endpoint be
        // the one that can drift the sum away from its parts
        if ($product->variants()->exists()) {
            unset($fields['stock']);
        }

        if ($request->hasFile('photo') || ! empty($data['remove_photo'])) {
            if ($product->photo_path) {
                Storage::disk('public')->delete($product->photo_path);
            }
            $fields['photo_path'] = $request->hasFile('photo') ? $request->file('photo')->store('product-photos', 'public') : null;
        }

        // see docs/FIX_PLAN.md's "শেয়ার্ড ক্যাটালগ" design note — a branch's
        // own linked copy of a main-shop product has its shared fields
        // (name/price/category/etc.) owned by the main shop from now on;
        // only what always stays branch-local can actually change here.
        // Silent, not an error — the edit sheet already disables these
        // inputs, so a normal save only ever sends back their own
        // unchanged values anyway; this is just defense in depth.
        if ($product->master_product_id) {
            $fields = array_intersect_key($fields, array_flip(['stock', 'reorder_point', 'discount_price']));
        }

        // Routed through applyStockDelta(), not a plain column overwrite —
        // see docs/FIX_PLAN.md's Phase 38 design note (shared_stock_pool).
        // Harmless no-op change in behavior for every shop not using that
        // feature (same net SQL, just expressed as a delta); for a pooled
        // branch, editing the number on THIS form must still move the one
        // shared pool value, not silently desync this one row from it.
        if (array_key_exists('stock', $fields)) {
            $newStock = $fields['stock'];
            unset($fields['stock']);
            $product->update($fields);
            $product->applyStockDelta((float) $newStock - (float) $product->stock);
        } else {
            $product->update($fields);
        }

        // a branch's own copy never owns its tiers — same reasoning as
        // wholesale_price above, enforced here too since price_tiers isn't
        // a plain column $fields already guards
        if (! $product->master_product_id) {
            $this->syncPriceTiers($product, $data['price_tiers'] ?? []);
        }

        $this->syncToBranchesIfSharedCatalog($product);

        return back()->with('success', "{$product->name} updated.");
    }

    /** Full replace — simplest correct option for a handful of rows per product, same approach ProductVariantController takes for a product's whole variant set on certain bulk edits. */
    private function syncPriceTiers(Product $product, array $tiers): void
    {
        $product->priceTiers()->delete();

        foreach ($tiers as $tier) {
            ProductPriceTier::create([
                'shop_id' => $product->shop_id,
                'product_id' => $product->id,
                'min_qty' => $tier['min_qty'],
                'price' => $tier['price'],
            ]);
        }
    }

    /** See docs/FIX_PLAN.md's "শেয়ার্ড ক্যাটালগ" design note — only a main shop (no parent_shop_id) with the opt-in shared_catalog feature and at least one branch ever propagates; a no-op for every other shop. */
    private function syncToBranchesIfSharedCatalog(Product $product): void
    {
        $shop = Tenancy::shop();
        if (! $shop->parent_shop_id && $shop->hasFeature('shared_catalog')) {
            CatalogSync::syncProductToBranches($shop, $product);
        }
    }

    public function destroy(Product $product)
    {
        $this->authorize('delete', $product);

        // Baby Park live (2026-11-23): "cannot delete a product" with
        // nothing in laravel.log to go on. The soft delete fans out
        // (Product::deleted(): barcode release, pooled-sibling cascade with
        // activity logs) — any failure in that chain must leave BOTH a
        // log line that names the product and a message the owner can
        // read, never a half-done cascade or a silent no-op.
        try {
            DB::transaction(fn () => $product->delete()); // soft delete — keeps historical sale_items intact
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('product.delete failed', [
                'product_id' => $product->id,
                'shop_id' => $product->shop_id,
                'user_id' => auth()->id(),
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => collect(explode("\n", $e->getTraceAsString()))->take(6)->implode(' | '),
            ]);

            return back()->withErrors([
                'delete' => "পণ্যটি মুছা যায়নি — '{$product->name}' (#{$product->id})। কারিগরি ত্রুটি লগ করা হয়েছে, আবার চেষ্টা করুন বা অ্যাডমিনকে জানান।",
            ]);
        }

        return back()->with('success', 'Product removed.');
    }

    /**
     * Translates the product form's stock_mode into what actually gets
     * stored. 'tracked' behaves exactly as before (a real, admin-typed
     * count) — 'untracked'/'toggle' are restaurant-only concepts (see
     * Stock/Index.vue's isRestaurant gate) with nothing numeric to save:
     * 'untracked' stock is never read by anything, 'toggle' stores a plain
     * 1/0 available flag in the same column (see Product::isMarkedAvailable()).
     */
    private function resolveStock(array $data): array
    {
        $mode = $data['stock_mode'] ?? Product::STOCK_MODE_TRACKED;

        return [
            'stock_mode' => $mode,
            'stock' => match ($mode) {
                Product::STOCK_MODE_TOGGLE => ($data['available'] ?? true) ? 1 : 0,
                Product::STOCK_MODE_UNTRACKED => 0,
                default => $data['stock'],
            },
        ];
    }

    /** The quick "আজ আছে / আজ শেষ" switch on the Stock list — only meaningful for a 'toggle'-mode product. */
    public function updateAvailability(Request $request, Product $product)
    {
        $this->authorize('update', $product);

        if ($product->stock_mode !== Product::STOCK_MODE_TOGGLE) {
            abort(422, 'এই পণ্যটি "আছে/শেষ" মোডে নেই।');
        }

        $data = $request->validate(['available' => ['required', 'boolean']]);
        $product->update(['stock' => $data['available'] ? 1 : 0]);

        return back()->with('success', $data['available'] ? "{$product->name} আবার চালু করা হয়েছে।" : "{$product->name} আজকের জন্য শেষ করা হয়েছে।");
    }

    /** Quick per-product toggle on the catalog settings page (CatalogSettingController::index) — see docs/FIX_PLAN.md's "ডিজিটাল ক্যাটালগ" design note. */
    public function updateCatalogVisibility(Request $request, Product $product)
    {
        $this->authorize('update', $product);

        $data = $request->validate(['show_in_catalog' => ['required', 'boolean']]);
        $product->update(['show_in_catalog' => $data['show_in_catalog']]);

        return back();
    }

    /** Pick a product, add received qty ("stock in"). */
    /**
     * The brand field to persist — only for a shop with the feature, and
     * only an id this shop actually owns (tenant-scoped find; a foreign
     * id silently becomes "no brand" rather than an error, matching the
     * owner's "missing shows Nil" rule).
     *
     * @return array<string, int|null>
     */
    private function brandField(array $data): array
    {
        if (! \App\Support\Tenancy::shop()?->hasFeature('brands')) {
            return [];
        }

        $brandId = ! empty($data['brand_id']) ? \App\Models\Brand::find($data['brand_id'])?->id : null;

        return ['brand_id' => $brandId];
    }

    /**
     * Seaman live report: the product sheet showed the supplier (🚚) but
     * had no way to SET it — only stock-in did. Same contract as
     * brandField(): feature-gated, tenant-resolved, a foreign id quietly
     * becomes "no supplier" (Nil), and shops without the feature see no
     * change at all because the key is simply absent.
     */
    private function supplierField(array $data): array
    {
        if (! array_key_exists('supplier_id', $data) || ! \App\Support\Tenancy::shop()?->hasFeature('suppliers')) {
            return [];
        }

        $supplierId = ! empty($data['supplier_id']) ? \App\Models\Supplier::find($data['supplier_id'])?->id : null;

        return ['supplier_id' => $supplierId];
    }

    public function stockIn(Product $product)
    {
        $this->authorize('update', $product);

        $data = request()->validate([
            'qty' => ['required', 'numeric', 'min:0.001', ...($product->sold_by_weight ? [] : ['integer'])],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'batch_no' => ['nullable', 'string', 'max:100'],
            'expiry_date' => ['nullable', 'date'],
            'imeis' => ['nullable', 'string'],
            'warranty_expiry' => ['nullable', 'date'],
            'supplier_id' => ['nullable', 'integer'], // Phase 4 — rides into the intake ledger
            'payment_method' => ['nullable', 'in:cash,bank,credit'], // see SupplierPayable
        ]);

        $supplierId = ! empty($data['supplier_id']) ? \App\Models\Supplier::find($data['supplier_id'])?->id : null;

        if ($product->variants()->exists()) {
            abort(422, 'এটি ভ্যারিয়েন্ট পণ্য — প্রতিটি ভ্যারিয়েন্টের স্টক আলাদাভাবে যোগ করুন।');
        }

        $imeis = \App\Support\SerialStock::parseList($data['imeis'] ?? null);
        if ($imeis && count($imeis) !== (int) $data['qty']) {
            $given = count($imeis);
            return back()->withErrors(['imeis' => "IMEI সংখ্যা ({$given}) স্টকের পরিমাণের ({$data['qty']}) সাথে মিলছে না।"]);
        }

        DB::transaction(function () use ($product, $data, $imeis, $supplierId) {
            // D10: a stock-in paid in cash/bank moves money (SupplierPayable::apply) — shop row FIRST (see ShopLock)
            \App\Support\ShopLock::acquire();

            // Product uses SoftDeletes — if it was deleted between the route
            // resolving $product and this re-fetch (double-submit, a second
            // tab), $locked would be null and StockIn::apply()'s strict
            // Product type-hint would throw an uncaught TypeError (raw 500)
            // instead of a friendly error. Same guard already used by
            // ProductVariantController::stockIn() for the identical race.
            $locked = Product::whereKey($product->id)->lockForUpdate()->first();
            if (! $locked) {
                abort(422, 'এই পণ্যটি মুছে ফেলা হয়েছে।');
            }

            // Khaled live: this quick stock-in never wrote a LINE, so on a
            // line-tracked shop the supplier picked here was invisible to
            // the supplier filter/search and the per-lot display — same
            // gap the grid and the variant "+" button had. A weighed
            // product can't have lines at all (ProductSourceController
            // refuses them too), and a shop without source_lines keeps
            // StockIn::apply exactly as before.
            $line = null;
            if (\App\Support\Tenancy::shop()?->hasFeature('source_lines') && ! $locked->sold_by_weight) {
                $paidCostForLine = isset($data['cost']) ? (float) $data['cost'] : (float) ($locked->cost ?? 0);
                $line = \App\Models\ProductSource::upsertLine(
                    \App\Support\Tenancy::id(), $locked->id, null,
                    $supplierId, null, (float) $data['qty'], $paidCostForLine, null,
                    (float) $locked->price
                );
                $locked->applyStockDelta((float) $data['qty']);
                // mirror cost rides the line's cost — never a cross-supplier blend (see ProductSource)
                $locked->update(['cost' => $line->cost]);
            } else {
                \App\Support\StockIn::apply($locked, (float) $data['qty'], $data['cost'] ?? null);
            }
            // the intake ledger ("কত টাকার মাল উঠেছে") — same transaction
            \App\Support\IntakeLedger::record($locked, null, (float) $data['qty'], isset($data['cost']) ? (float) $data['cost'] : null, 'product_stock_in', $supplierId, $line?->id);

            $paidCost = isset($data['cost']) ? (float) $data['cost'] : (float) $locked->cost;
            \App\Support\SupplierPayable::apply($supplierId, $data['payment_method'] ?? null, $paidCost * (float) $data['qty']);

            $shop = \App\Support\Tenancy::shop();
            // batch/FEFO tracking is an integer-quantity pharmacy layer — a
            // weighed product's fractional stock-in has no batch of its own
            // to describe, so it's skipped rather than truncated into one
            if ($shop?->hasFeature('batch_tracking') && ! $locked->sold_by_weight) {
                \App\Support\BatchStock::receive($locked, (int) $data['qty'], $data['batch_no'] ?? null, $data['expiry_date'] ?? null, $data['cost'] ?? null);
            }
            if ($shop?->hasFeature('serial_tracking') && $imeis) {
                \App\Support\SerialStock::receive($locked, $imeis, $data['warranty_expiry'] ?? null, $data['cost'] ?? null);
            }

            \App\Support\Activity::log('product.stockIn', "'{$locked->name}'-এ {$data['qty']} স্টক যোগ করা হয়েছে।", $locked, [
                'qty' => $data['qty'], 'cost' => $data['cost'] ?? null,
            ]);
        });

        return back()->with('success', 'Stock updated.');
    }

    /**
     * Checked by the Smart Scan sheet the instant a barcode is decoded,
     * before the owner types anything else — "this is already a product
     * in your catalog" is far more useful said immediately than as a
     * uniqueness error after they've filled out a whole new-product form.
     * Matches by barcode on either a plain product or a variant (a scanned
     * barcode on a clothing/shoe label is usually the variant's own, not
     * the parent product's) — tenant-scoped automatically, like every other
     * Product/ProductVariant query.
     */
    public function barcodeLookup(string $barcode)
    {
        $product = Product::where('barcode', $barcode)->first(['id', 'name', 'price', 'stock', 'emoji']);
        if ($product) {
            return response()->json(['exists' => true, 'product' => $product]);
        }

        $variant = \App\Models\ProductVariant::where('barcode', $barcode)->with('product:id,name,emoji')->first();
        if ($variant) {
            return response()->json(['exists' => true, 'product' => [
                'id' => $variant->product_id, 'name' => $variant->product?->name, 'emoji' => $variant->product?->emoji,
                'variant_label' => $variant->label(), 'price' => $variant->price, 'stock' => $variant->stock,
            ]]);
        }

        return response()->json(['exists' => false, 'product' => null]);
    }
}
