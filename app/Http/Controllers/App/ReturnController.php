<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SalesReturn;
use App\Models\Shop;
use App\Support\Activity;
use App\Support\BatchStock;
use App\Support\SerialStock;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReturnController extends Controller
{
    public function index()
    {
        $shop = Shop::findOrFail(Tenancy::id());

        $products = Product::with(['variants' => fn ($q) => $q->orderBy('size')->orderBy('color')])
            ->get(['id', 'name', 'price', 'stock', 'barcode'])
            ->map(fn (Product $p) => $this->presentProductForPicker($p));

        return \Inertia\Inertia::render('App/Returns/Index', [
            'returnWindowDays' => $shop->return_window_days,
            'products' => $products,
        ]);
    }

    /**
     * Barcode lookup for the exchange "new item" picker's scanner (camera +
     * hardware) — same matching precedence as PosController::barcode()
     * (a variant's own barcode first, since it's more specific), but
     * returns the same cost-free shape as index()'s products prop. Never
     * reuse PosController::barcode() directly here — it returns the full
     * Product model including cost/margin, which this page deliberately
     * never ships to the browser (see presentProductForPicker).
     */
    /**
     * Baby Park live bug ("exchange e scanner product not found") traced to
     * this endpoint never having had the same scan resolution as the main
     * POS screen — just a bare exact-string match, none of
     * App\Support\BarcodeResolver's tiers/ZV-ZC-short-codes/cross-branch
     * fallback. See that class's own docblock.
     */
    public function barcodeLookup(string $barcode)
    {
        $result = \App\Support\BarcodeResolver::resolve($barcode);
        if (! $result['found']) {
            return response()->json(['found' => false], 404);
        }

        $response = ['found' => true, 'product' => $this->presentProductForPicker($result['product'])];
        if (isset($result['variant_id'])) {
            $response['variant_id'] = $result['variant_id'];
        }
        if (isset($result['color'])) {
            $response['color'] = $result['color'];
        }

        return response()->json($response);
    }

    /**
     * Only what the exchange's "new item" picker needs — deliberately no
     * `cost`/`profit`, same reasoning as BarcodeLabelController: a cashier
     * granted `returns` but not `stock`/cost-visibility must never have
     * margin data shipped to their browser just because this page needs a
     * product list for picking a replacement item.
     */
    private function presentProductForPicker(Product $p): array
    {
        // effectivePrice() reads the parent when a variant has no price of its own — hand it the one already loaded
        // instead of letting every variant fetch it again (1,400 queries on a 1,400-variant shop)
        $p->variants->each(fn (ProductVariant $v) => $v->setRelation('product', $p));

        return [
            'id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price, 'stock' => (float) $p->stock, 'barcode' => $p->barcode,
            'variants' => $p->variants->sortBy(['size', 'color'])->values()->map(fn (ProductVariant $v) => [
                'id' => $v->id, 'size' => $v->size, 'color' => $v->color, 'label' => $v->label(),
                'price' => $v->effectivePrice(), 'stock' => $v->stock, 'barcode' => $v->barcode,
            ]),
        ];
    }

    /**
     * Unchanged — the original no-receipt "lifetime cap" return flow for
     * shops that don't keep/ask for an invoice. process() below is the new,
     * separate invoice-linked return/exchange flow; this one stays exactly
     * as it was so nothing that already depends on it breaks.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'product_variant_id' => ['nullable', 'integer'],
            'product_batch_id' => ['nullable', 'exists:product_batches,id'],
            'qty' => ['required', 'numeric', 'min:0.001'],
            'refund' => ['required', 'numeric', 'min:0'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        DB::transaction(function () use ($data) {
            $product = Product::withCount('variants')->whereKey($data['product_id'])->lockForUpdate()->firstOrFail();

            if ($product->variants_count > 0 && empty($data['product_variant_id'])) {
                throw ValidationException::withMessages([
                    'qty' => "{$product->name}-এর সাইজ/রং আছে — একটা নির্দিষ্ট ভ্যারিয়েন্ট বেছে ফেরত নিন।",
                ]);
            }
            if ($product->variants_count === 0 && ! empty($data['product_variant_id'])) {
                throw ValidationException::withMessages([
                    'product_variant_id' => "{$product->name}-এর কোনো ভ্যারিয়েন্ট নেই।",
                ]);
            }

            if (! $product->sold_by_weight && floor($data['qty']) != $data['qty']) {
                throw ValidationException::withMessages([
                    'qty' => "{$product->name}-এর পরিমাণ পূর্ণ সংখ্যা হতে হবে।",
                ]);
            }

            $variant = null;
            if (! empty($data['product_variant_id'])) {
                $variant = ProductVariant::whereKey($data['product_variant_id'])->lockForUpdate()->first();
                if (! $variant || $variant->product_id !== $product->id) {
                    throw ValidationException::withMessages([
                        'product_variant_id' => 'এই ভ্যারিয়েন্টটি সঠিক নয়।',
                    ]);
                }
            }

            $everSold = (float) SaleItem::where('product_id', $product->id)
                ->when($variant, fn ($q) => $q->where('product_variant_id', $variant->id), fn ($q) => $q->whereNull('product_variant_id'))
                ->whereHas('sale')
                ->selectRaw('COALESCE(SUM(qty * unit_factor), 0) as total')
                ->value('total');
            $alreadyReturned = (float) SalesReturn::where('product_id', $product->id)
                ->when($variant, fn ($q) => $q->where('product_variant_id', $variant->id), fn ($q) => $q->whereNull('product_variant_id'))
                ->sum('qty');
            $returnable = $everSold - $alreadyReturned;

            if ($data['qty'] > $returnable) {
                throw ValidationException::withMessages([
                    'qty' => "এই পণ্যের সর্বোচ্চ {$returnable} ইউনিট ফেরত নেওয়া যাবে (এর বেশি কখনো বিক্রিই হয়নি)।",
                ]);
            }

            $batch = null;
            if (! empty($data['product_batch_id'])) {
                $batch = ProductBatch::whereKey($data['product_batch_id'])->lockForUpdate()->first();
                if (! $batch || $batch->product_id !== $product->id) {
                    throw ValidationException::withMessages([
                        'product_batch_id' => 'এই ব্যাচটি এই পণ্যের জন্য সঠিক নয়।',
                    ]);
                }
            }

            $variant?->applyStockDelta($data['qty']);
            $product->applyStockDelta($data['qty']);
            $batch?->increment('qty', $data['qty']);

            SalesReturn::create([
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'product_batch_id' => $batch?->id,
                'user_id' => Auth::guard('web')->id() ?? Auth::guard('sanctum')->id(),
                'qty' => $data['qty'],
                'refund' => $data['refund'],
                'phone' => $data['phone'] ?? null,
                'date' => now()->toDateString(),
                'type' => 'return',
            ]);

            Shop::whereKey(Tenancy::id())->decrement('cash_balance', $data['refund']);
        });

        return back()->with('success', 'Return recorded.');
    }

    /**
     * Finds the original bill(s) a counter return/exchange is against — by
     * invoice number (partial match), customer phone (exact), or a scanned
     * product/variant barcode. Searches every shop sharing this one's
     * business root (itself, for a shop with no branches — identical to the
     * old plain tenant scope there), not just the exact active shop_id — a
     * branch can take back a sale that happened at a sibling branch (Khaled's
     * explicit ask: "branch এর বিল অন্য branch এ ফেরত/এক্সচেঞ্জ"). An
     * unrelated shop outside this business is still completely invisible —
     * businessShopIds() never reaches past this one's own root.
     *
     * `sale_id` is the direct-link variant — Sales/Show.vue's own "ফেরত /
     * এক্সচেঞ্জ" button sends the sale it's already looking at straight here
     * instead of making the cashier re-type/re-scan the invoice they're
     * already looking at.
     */
    public function lookup(Request $request)
    {
        $shop = Shop::findOrFail(Tenancy::id());
        $businessShopIds = Tenancy::businessShopIds($shop->id);

        // Eager-loading 'items' also applies SaleItem's own TenantScope by
        // default — for a cross-branch sale that would silently come back
        // empty (the items genuinely belong to the OTHER branch, not the
        // currently-active one), so it's unscoped explicitly here too.
        if ($saleId = $request->get('sale_id')) {
            // withoutGlobalScopes() drops the TENANT scope on purpose (a
            // cross-branch bill) — but it drops Sale's own 'active' scope
            // too, so the void filter has to come back by hand: a cancelled
            // bill must never be offered for return (audit, 2026-11-23)
            $sale = Sale::withoutGlobalScopes()->whereIn('shop_id', $businessShopIds)
                ->whereNull('voided_at')
                ->with(['customer', 'payments', 'items' => fn ($q) => $q->withoutGlobalScopes()])
                ->find($saleId);

            return response()->json(['sales' => $sale ? [$this->presentSale($sale, $shop)] : []]);
        }

        $q = trim((string) $request->get('q', ''));
        if ($q === '') {
            // New Valance (shoe_quick) only: "recent=1" lists the business's last live bills so the counter can tap one instead of typing an invoice
            // number. Every other shop (and every request without recent=1) gets the same empty answer as before.
            if ($request->boolean('recent') && $shop->hasFeature('shoe_quick')) {
                $recent = Sale::withoutGlobalScopes()->live()
                    ->whereIn('shop_id', $businessShopIds)
                    ->with(['customer', 'payments', 'items' => fn ($q) => $q->withoutGlobalScopes()])
                    ->latest('id')->limit(10)->get();

                return response()->json(['sales' => $recent->map(fn (Sale $sale) => $this->presentSale($sale, $shop))->values(), 'recent' => true]);
            }

            return response()->json(['sales' => []]);
        }

        // A scanned label usually encodes a ZV/ZC/ZL short code (see
        // BarcodeResolver), not a literal stored `barcode` column value —
        // resolve it to a product/variant id first so that scan, not just
        // a typed invoice number/phone/plain barcode, finds the sale.
        $resolved = \App\Support\BarcodeResolver::resolve($q);
        $resolvedProductId = ($resolved['found'] ?? false) ? $resolved['product']->id : null;
        $resolvedVariantId = $resolved['variant_id'] ?? null;

        // The resolver hands back THIS shop's row, but a sale at the sibling
        // branch stores the SIBLING's product/variant ids on its lines — so
        // "was this sticker sold anywhere?" has to match every row of the
        // same article/size across the business: the pool members, plus
        // any row carrying the same barcode (kept identical across branch
        // copies on purpose). Without this a sticker sold at Liberty and
        // scanned at Baby Park found nothing (Khaled, 2026-11-24).
        $productIds = collect();
        $variantIds = collect();
        if ($resolvedProductId) {
            $rp = $resolved['product'];
            $productIds = $rp->stockPoolMemberIds()->push($rp->id);
            if (filled($rp->barcode)) {
                $productIds = $productIds->merge(Product::withoutGlobalScopes()->whereIn('shop_id', $businessShopIds)->where('barcode', $rp->barcode)->pluck('id'));
            }
            $productIds = $productIds->unique()->values();

            if ($resolvedVariantId && ($rv = ProductVariant::withoutGlobalScopes()->find($resolvedVariantId))) {
                $variantIds = $rv->stockPoolMemberIds()->push($rv->id);
                if (filled($rv->barcode)) {
                    $variantIds = $variantIds->merge(ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $businessShopIds)->where('barcode', $rv->barcode)->pluck('id'));
                }
                $variantIds = $variantIds->unique()->values();
            }
        }

        $sales = Sale::withoutGlobalScopes()
            ->whereIn('shop_id', $businessShopIds)
            ->whereNull('voided_at') // same reason as the sale_id lookup above
            ->where(function ($query) use ($q, $productIds, $variantIds) {
                // dot-notation whereHas('items.product', ...) only drops
                // scopes on the FINAL relation in the chain — the
                // intermediate `items` (SaleItem) hop still carries its own
                // TenantScope by default, which would silently restrict a
                // cross-branch barcode scan back down to just the receiving
                // shop's own items. Chained manually instead so every hop is
                // explicitly unscoped.
                $query->where('invoice_no', 'like', "%{$q}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('phone', $q))
                    ->orWhereHas('items', fn ($i) => $i->withoutGlobalScopes()->whereHas('product', fn ($p) => $p->withoutGlobalScopes()->where('barcode', $q)))
                    ->orWhereHas('items', fn ($i) => $i->withoutGlobalScopes()->whereHas('variant', fn ($v) => $v->withoutGlobalScopes()->where('barcode', $q)));
                if ($productIds->isNotEmpty()) {
                    $query->orWhereHas('items', function ($i) use ($productIds, $variantIds) {
                        $i->withoutGlobalScopes()->whereIn('product_id', $productIds);
                        if ($variantIds->isNotEmpty()) {
                            // the exact size that was scanned, at whichever
                            // branch sold it — never a sibling size of the
                            // same article
                            $i->whereIn('product_variant_id', $variantIds);
                        }
                    });
                }
            })
            ->with(['customer', 'payments', 'items' => fn ($q) => $q->withoutGlobalScopes()])
            ->latest('id')
            ->limit(10)
            ->get();

        // What the scan itself resolved to, sales or not — so the screen
        // can tell "this sticker is a real product, just never sold at any
        // branch" apart from "no idea what this code is". Khaled: "scan
        // korle show hobe kon invoice-e sell hoyeche ... naholeo show korbe
        // eta sell kora hoyni".
        $resolvedOut = null;
        if ($resolvedProductId) {
            $variant = $resolvedVariantId ? ProductVariant::withoutGlobalScopes()->find($resolvedVariantId) : null;
            $resolvedOut = [
                'product_id' => $resolvedProductId,
                'product_name' => $resolved['product']->name,
                'variant_id' => $variant?->id,
                'variant_label' => $variant?->label(),
                'color' => $resolved['color'] ?? null,
            ];
        }

        return response()->json([
            'sales' => $sales->map(fn (Sale $sale) => $this->presentSale($sale, $shop))->values(),
            'resolved' => $resolvedOut,
        ]);
    }

    /** "Baby Park — শাখা ২": the name alone cannot tell two branches of one business apart. */
    private function shopLabel(?Shop $shop): string
    {
        return $shop ? trim($shop->name.($shop->area ? ' — '.$shop->area : '')) : '—';
    }

    /** The one sentence every screen shows when a bill belongs to another branch's counter. */
    private function crossBranchMessage(string $originName): string
    {
        return "এই বিলটি «{$originName}»-এ বিক্রি হয়েছে — ফেরত/এক্সচেঞ্জ ওই দোকান থেকেই করতে হবে (মালিক হলে উপরের দোকান বদলে ওই দোকানে গিয়ে করুন)।";
    }

    private function presentSale(Sale $sale, Shop $shop): array
    {
        $ageDays = (int) \Carbon\Carbon::parse($sale->date)->diffInDays(now());
        $withinWindow = $shop->return_window_days === null || $ageDays <= $shop->return_window_days;
        $isCrossBranch = $sale->shop_id !== $shop->id;

        return [
            'id' => $sale->id,
            'invoice_no' => $sale->invoice_no,
            'date' => $sale->date->toDateString(),
            'time' => $sale->time,
            'total' => (float) $sale->total,
            'subtotal' => (float) $sale->subtotal,
            'discount' => (float) $sale->discount,
            // what the customer actually handed over at checkout time —
            // "আগে কত টাকা দেওয়া হয়েছিল" in the exchange screen's money
            // summary. Same tendered/credit-sale branching as process()'s
            // own due-split below, kept in one place via tenderedFor().
            'tendered' => round($this->tenderedFor($sale), 2),
            'payment_mode' => $sale->payment_mode,
            // so the cashier can see at a glance this bill was sold at a
            // sibling branch, not this one, before processing the return
            'origin_shop_name' => $isCrossBranch ? $this->shopLabel(Shop::withoutGlobalScopes()->find($sale->shop_id)) : null,
            // a bill is returned/exchanged at the counter that sold it — the refund leaves THAT till and the profit stays in THAT shop's books
            'can_process_here' => ! $isCrossBranch,
            'blocked_message' => $isCrossBranch ? $this->crossBranchMessage($this->shopLabel(Shop::withoutGlobalScopes()->find($sale->shop_id))) : null,
            // the SALE's own shop, every time — "kon branch-e sell hoyeche"
            // must read the same whether it was this branch or the sibling
            'shop_name' => $isCrossBranch ? $this->shopLabel(Shop::withoutGlobalScopes()->find($sale->shop_id)) : $this->shopLabel($shop),
            'customer' => $sale->customer ? ['id' => $sale->customer->id, 'name' => $sale->customer->name, 'phone' => $sale->customer->phone] : null,
            'within_window' => $withinWindow,
            'window_days' => $shop->return_window_days,
            'age_days' => $ageDays,
            'items' => $sale->items->map(function (SaleItem $item) {
                // business-wide, not shop-scoped — a prior return against
                // this sale could have been processed at ANY branch (this
                // one, or a sibling), and all of it counts toward how much
                // of this line is still returnable
                $returnedQty = (float) SalesReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->sum('qty');

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name' => $item->product_name,
                    'variant_label' => $item->variant_label,
                    // lets the return screen scan a barcode to pick which
                    // sold line is being returned, same pattern as Rentals'
                    // matchRentalReturnItem — a variant's own barcode wins
                    // over the plain product barcode when both exist.
                    //
                    // Real live bug (Baby Park, a cross-branch return — the
                    // whole point of this screen): $item->variant/$item->
                    // product are normal BelongsTo relations, which carry
                    // the default tenant global scope even though $item
                    // itself was fetched withoutGlobalScopes() — when the
                    // CASHIER's active branch differs from the SALE's own
                    // branch, that scope silently filtered the product/
                    // variant row out, so this always came back null and
                    // scanning could never match anything. Looked up
                    // explicitly unscoped instead of trusting the relation.
                    'barcode' => ProductVariant::withoutGlobalScopes()->whereKey($item->product_variant_id)->value('barcode')
                        ?: Product::withoutGlobalScopes()->whereKey($item->product_id)->value('barcode'),
                    'qty' => (float) $item->qty,
                    'price' => (float) $item->price,
                    'discount' => (float) $item->discount,
                    'returned_qty' => $returnedQty,
                    'returnable_qty' => max(0, (float) $item->qty - $returnedQty),
                ];
            })->values(),
        ];
    }

    /**
     * The invoice-linked return/exchange flow. One DB transaction, every
     * row involved locked, so a double-tap or a second tab can't process
     * the same return twice any more than checkout can double-sell —
     * re-validating returnable_qty happens only after every lock is held.
     */
    public function process(Request $request)
    {
        $data = $request->validate([
            'sale_id' => ['required', 'integer'],
            'action' => ['required', Rule::in(['refund', 'exchange'])],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.sale_item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001'],
            // 'lost' — see docs/FIX_PLAN.md's Phase 34 design note. Same
            // accounting treatment as 'damaged' (full write-off via the
            // existing Damage model), differing only in why.
            'lines.*.condition' => ['required', Rule::in(['resalable', 'damaged', 'lost'])],
            // free-text, one per return event — "editable return reasons"
            'reason' => ['nullable', 'string', 'max:255'],
            'override_window' => ['nullable', 'boolean'],
            'new_items' => ['nullable', 'array'],
            'new_items.*.product_id' => ['required_with:new_items', 'integer'],
            'new_items.*.product_variant_id' => ['nullable', 'integer'],
            'new_items.*.qty' => ['required_with:new_items', 'numeric', 'min:0.001'],
            // a discount on the new item(s) given in an exchange — the
            // cashier's own ask ("new item e discount dile koto ashbe"):
            // clamped against the new items' own total inside
            // createExchangeSale(), never trusted at face value here
            'new_items_discount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', Rule::in(Tenancy::shop()?->hasFeature('pay_bank_card') ? ['cash', 'bkash', 'nagad', 'bank', 'card'] : ['cash', 'bkash', 'nagad'])],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
        ]);

        $result = DB::transaction(function () use ($data) {
            // $shopId is the RECEIVING branch — whichever one is physically
            // processing this return/exchange right now. $sale may belong
            // to a SIBLING branch entirely (Khaled's explicit ask: a branch
            // can take back a sale made elsewhere) — every money/stock
            // movement below settles against the RECEIVING branch
            // ($lockedShop), never the sale's own origin shop.
            $shopId = Tenancy::id();
            $userId = Auth::guard('web')->id() ?? Auth::guard('sanctum')->id();
            $lockedShop = Shop::whereKey($shopId)->lockForUpdate()->firstOrFail();
            $businessShopIds = Tenancy::businessShopIds($shopId);

            $sale = Sale::withoutGlobalScopes()->whereIn('shop_id', $businessShopIds)
                ->with('payments')->whereKey($data['sale_id'])->lockForUpdate()->first();
            if (! $sale) {
                abort(404, 'এই বিলটি পাওয়া যায়নি।');
            }
            // withoutGlobalScopes() above also dropped Sale's 'active'
            // scope (cross-branch bills need the tenant scope gone), so the
            // void check is explicit: a cancelled bill has nothing to return
            // against — real stock and cash would move for no sale
            // (found by the 2026-11-23 pool-correctness audit)
            abort_if($sale->isVoided(), 422, 'এই বিলটি বাতিল করা হয়েছে, ফেরত নেওয়া যাবে না।');
            $isCrossBranch = $sale->shop_id !== $shopId;
            // Khaled, 2026-11-27: "j dokan theke sell hoiche ei dokan theke exchange korte hobe" — a bill is taken back at
            // the counter that sold it. (This used to let a sibling branch take it, and the refund then left the wrong
            // till and the loss landed in the wrong branch's books.) The lookup still shows the bill, so the cashier
            // can see where to send the customer.
            if ($isCrossBranch) {
                abort(422, $this->crossBranchMessage($this->shopLabel(Shop::withoutGlobalScopes()->find($sale->shop_id))));
            }

            $ageDays = (int) \Carbon\Carbon::parse($sale->date)->diffInDays(now());
            $withinWindow = $lockedShop->return_window_days === null || $ageDays <= $lockedShop->return_window_days;
            $user = Auth::guard('web')->user();
            $overrideRequested = (bool) ($data['override_window'] ?? false);
            if (! $withinWindow && ! ($user && $user->isOwner() && $overrideRequested)) {
                throw ValidationException::withMessages([
                    'sale_id' => "এই বিলের ফেরত নেওয়ার সময়সীমা ({$lockedShop->return_window_days} দিন) পার হয়ে গেছে। শুধু মালিক এটি override করতে পারবেন।",
                ]);
            }

            // Customer is already business-wide by design (see Customer::class
            // / BusinessScope) — works unchanged whether this sale's customer
            // was first registered at this branch or a sibling one.
            $customer = $sale->customer_id ? Customer::whereKey($sale->customer_id)->lockForUpdate()->first() : null;

            $saleItems = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)
                ->whereIn('id', collect($data['lines'])->pluck('sale_item_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $totalRefund = 0.0;
            $totalCost = 0.0;
            $returnRows = [];

            foreach ($data['lines'] as $line) {
                $item = $saleItems->get($line['sale_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['lines' => 'এই বিলের একটি আইটেম খুঁজে পাওয়া যায়নি।']);
                }

                $returnQty = (float) $line['qty'];
                // business-wide, not shop-scoped — a prior return against
                // this line could have already been processed at a sibling
                // branch, and all of it counts against what's still returnable
                $alreadyReturned = (float) SalesReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->sum('qty');
                $returnable = (float) $item->qty - $alreadyReturned;

                if ($returnQty > $returnable + 0.0001) {
                    throw ValidationException::withMessages([
                        'lines' => "{$item->product_name}: সর্বোচ্চ {$returnable} ইউনিট ফেরত নেওয়া যাবে।",
                    ]);
                }

                [$refund, $cost] = $this->lineRefundAndCost($item, $sale, $returnQty, $alreadyReturned);
                $totalRefund += $refund;
                $totalCost += $cost;

                $condition = $line['condition'];

                // Batch/IMEI-serial bookkeeping belongs to whichever shop
                // actually holds those rows — the sale's ORIGIN shop, not
                // necessarily the one processing the return. Restoring it
                // into the wrong shop's batches, or decrementing
                // products.stock at the origin while crediting a totally
                // different shop's stock, would corrupt both sides' books.
                // Blocked with a clear message for now, same fallback
                // StockTransferController already uses for the same reason.
                if ($isCrossBranch && (! empty($item->batch_allocations) || $item->product_serial_id)) {
                    throw ValidationException::withMessages([
                        'lines' => "{$item->product_name}: এটি ব্যাচ/সিরিয়াল ট্র্যাক করা পণ্য — অন্য শাখার বিক্রি হওয়া এই ধরনের পণ্য এখনো ক্রস-ব্র্যাঞ্চ ফেরত নেওয়া যায় না। মূল শাখা থেকে প্রসেস করুন।",
                    ]);
                }

                // Same-branch return (the overwhelming majority): the
                // original product/variant row IS the target, exactly as
                // before. Cross-branch: resolve (or create, same
                // barcode-then-name match StockTransfer/CatalogSync already
                // use) the equivalent row in the RECEIVING shop's own
                // catalog — stock goes back to whichever branch is actually
                // taking the return, never the origin shop's inventory.
                [$targetProduct, $targetVariant] = $this->resolveReceivingProductAndVariant($item, $shopId, $isCrossBranch);

                if ($condition === 'resalable') {
                    if ($targetVariant) {
                        $targetVariant->applyStockDelta($returnQty);
                        $targetProduct->applyStockDelta($returnQty);

                        // Part 1 (source_lines) — restock the EXACT lot this
                        // sale actually depleted, same-branch only (a
                        // cross-branch return's "target" is a different
                        // shop's different row — "the originating line"
                        // doesn't carry over, so that case is left to the
                        // mirror-only restock above, unchanged)
                        if (! $isCrossBranch && $item->product_source_id) {
                            $originLine = ProductSource::whereKey($item->product_source_id)->lockForUpdate()->first();
                            if ($originLine && $originLine->product_variant_id === $targetVariant->id) {
                                $originLine->applyStockDelta($returnQty);
                            }
                        }
                    } else {
                        $targetProduct->applyStockDelta($returnQty * (float) $item->unit_factor);

                        // Part 1 — a plain product's own lot, base retail
                        // line only (unit_factor 1): a pack-unit conversion
                        // isn't lot-aware, same exclusion checkout itself applies
                        if (! $isCrossBranch && $item->product_source_id && (float) $item->unit_factor === 1.0) {
                            $originLine = ProductSource::whereKey($item->product_source_id)->lockForUpdate()->first();
                            if ($originLine && $originLine->product_id === $targetProduct->id && $originLine->product_variant_id === null) {
                                $originLine->applyStockDelta($returnQty);
                            }
                        }

                        if (! $isCrossBranch) {
                            // Batch stock restores proportionally for a
                            // partial return too (see
                            // BatchStock::restorePartial) — $priorBatchRestored
                            // is whatever an earlier partial return of this
                            // same line already put back, so two partial
                            // returns of one line never double-restore.
                            $priorBatchRestored = (float) SalesReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->where('condition', 'resalable')->sum('qty');
                            BatchStock::restorePartial($item->batch_allocations, $priorBatchRestored, $returnQty);

                            // A serial-tracked item is always sold one at a
                            // time (qty=1) — there's no such thing as a
                            // genuinely partial return of it, so only flip it
                            // back to in_stock when the whole line comes back.
                            if (abs($returnQty - (float) $item->qty) < 0.0001) {
                                SerialStock::restore($item->product_serial_id);
                            }
                        }
                    }
                } else {
                    // 'lost' and 'damaged' are the same write-off, differing
                    // only in why — see docs/FIX_PLAN.md's Phase 34 design note
                    $damageReason = $condition === 'lost'
                        ? 'কাস্টমার ফেরত — পার্সেল হারিয়ে গেছে'
                        : 'কাস্টমার ফেরত — বিক্রিযোগ্য না';
                    Damage::create([
                        'product_id' => $targetProduct->id,
                        'product_variant_id' => $targetVariant?->id,
                        // Part 1 — pure traceability, no stock mutation here
                        // (the stock already left at the original sale and
                        // stays gone — a write-off is not a restock)
                        'product_source_id' => ! $isCrossBranch ? $item->product_source_id : null,
                        'qty' => $returnQty,
                        'reason' => $damageReason.($isCrossBranch ? ' (অন্য শাখার বিক্রি)' : ''),
                        'loss' => $cost,
                        'date' => now()->toDateString(),
                    ]);
                }

                $returnRows[] = [
                    'item' => $item,
                    'target_product_id' => $targetProduct->id,
                    'target_variant_id' => $targetVariant?->id,
                    'qty' => $returnQty,
                    'refund' => $refund,
                    'cost' => $cost,
                    'condition' => $condition,
                ];
            }

            // settle the refund: whatever portion of the ORIGINAL sale was
            // still on credit (never actually collected) reduces the
            // customer's due instead of being paid out as cash — the shop
            // never held that money to begin with.
            $tendered = $this->tenderedFor($sale);
            $dueAtCheckout = max(0, (float) $sale->total - $tendered);
            $refundDuePortion = (float) $sale->total > 0 ? round($totalRefund * $dueAtCheckout / (float) $sale->total, 2) : 0.0;
            $refundCashPortion = round($totalRefund - $refundDuePortion, 2);

            $pointsDeducted = null;
            if ($customer && $sale->points_earned && (float) $sale->total > 0) {
                $pointsDeducted = (int) max(0, min($customer->loyalty_points, round($sale->points_earned * ($totalRefund / (float) $sale->total))));
            }

            $isExchange = $data['action'] === 'exchange' && ! empty($data['new_items']);
            $exchangeSale = null;
            $dueApplied = 0.0;
            $cashLeg = $bankLeg = null; // set by a plain refund below; an exchange settles through its own sale

            if ($isExchange) {
                $exchangeSale = $this->createExchangeSale($data, $shopId, $userId, $lockedShop, $customer, $totalRefund, $sale);
                $exchangeSale->load('items'); // the memo needs to list what was given (see Returns/Index.vue), same as Sales/Show.vue already loads items for a sale's own detail page
            } else {
                // refundDuePortion is the share of THIS refund attributable to
                // money the shop never actually collected at checkout time —
                // but by the time of the return, the customer may have since
                // paid some or all of that due down already. Only reduce due
                // by what's actually still outstanding; whatever refund
                // portion can't be absorbed there (because due has already
                // been settled) must still go out as cash, or that money
                // simply vanishes from both books.
                if ($refundDuePortion > 0 && $customer) {
                    $dueApplied = min($refundDuePortion, (float) $customer->due);
                    $customer->due = (float) $customer->due - $dueApplied;
                }
                $cashOut = round($refundCashPortion + ($refundDuePortion - $dueApplied), 2);
                // D2: the money goes back the way the customer paid — bKash/Nagad/gateway money comes off the bank
                // balance, cash off the drawer, a split payment in its own proportions (refundLegs()).
                [$cashLeg, $bankLeg] = $this->refundLegs($sale, $cashOut);
                if ($cashLeg != 0) {
                    // deliberately allowed to go negative, same reasoning as
                    // the original store() flow — a refund bigger than
                    // cash-on-hand is a real shortfall that must stay visible
                    $lockedShop->cash_balance = (float) $lockedShop->cash_balance - $cashLeg;
                }
                if ($bankLeg != 0) {
                    $lockedShop->bank_balance = (float) $lockedShop->bank_balance - $bankLeg;
                }
            }

            if ($pointsDeducted) {
                $customer->decrement('loyalty_points', $pointsDeducted);
            }
            if ($customer) {
                $customer->save();
            }
            $lockedShop->save();

            // D2/D11: where each return line's money went (cash drawer / bank / customer's due) — plain refunds only; an
            // exchange settles through its own sale and keeps these NULL like every row written before this change
            $legs = $cashLeg === null ? [] : $this->spreadLegs($returnRows, $totalRefund, $dueApplied, $cashLeg, $bankLeg);

            $createdReturns = [];
            foreach ($returnRows as $i => $row) {
                $createdReturns[] = SalesReturn::create([
                    'refund_due' => $legs[$i][0] ?? null,
                    'refund_cash' => $legs[$i][1] ?? null,
                    'refund_bank' => $legs[$i][2] ?? null,
                    // the RECEIVING shop's own product/variant row — never
                    // the original sale_item's product_id/product_variant_id
                    // directly, which belongs to the sale's origin shop for a
                    // cross-branch return and would be a meaningless (or
                    // worse, a coincidentally-real-but-wrong) id in this
                    // shop's own products table
                    'product_id' => $row['target_product_id'],
                    'product_variant_id' => $row['target_variant_id'],
                    'sale_id' => $sale->id,
                    'sale_item_id' => $row['item']->id,
                    'customer_id' => $customer?->id,
                    'exchange_sale_id' => $exchangeSale?->id,
                    'user_id' => $userId,
                    'qty' => $row['qty'],
                    'refund' => $row['refund'],
                    'cost' => $row['cost'],
                    'condition' => $row['condition'],
                    'reason' => $data['reason'] ?? null,
                    'type' => $isExchange ? 'exchange' : 'return',
                    'applied_to_due' => $dueApplied > 0,
                    'loyalty_points_deducted' => $pointsDeducted,
                    'phone' => $customer?->phone,
                    'date' => now()->toDateString(),
                ]);
            }

            Activity::log(
                $isExchange ? 'return.exchange' : 'return.process',
                "মেমো '{$sale->invoice_no}' থেকে ".count($returnRows)." আইটেম ".($isExchange ? 'এক্সচেঞ্জ' : 'ফেরত')." করা হয়েছে, মোট ৳".round($totalRefund, 2),
                $sale,
                ['refund' => round($totalRefund, 2), 'cost' => round($totalCost, 2)]
            );

            // Online order hook — see docs/FIX_PLAN.md's Phase 34 design
            // note. A FULL return (every sale item now fully returned)
            // flips the order to 'returned', regardless of which status it
            // was in before, as long as it isn't already terminal. A
            // partial return deliberately leaves the order's own status
            // untouched — it's an accounting event against the Sale, not a
            // new lifecycle state.
            // NOT OnlineOrder::TERMINAL_STATUSES — that list includes
            // 'delivered', which is exactly the normal starting point a
            // return is processed from, not a state this hook should skip
            $onlineOrder = OnlineOrder::withoutGlobalScopes()->where('sale_id', $sale->id)->first();
            if ($onlineOrder && ! in_array($onlineOrder->status, ['returned', 'cancelled'], true)) {
                $allItems = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->get();
                $fullyReturned = $allItems->every(function (SaleItem $item) {
                    $returnedQty = (float) SalesReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->sum('qty');

                    return $returnedQty >= (float) $item->qty - 0.0001;
                });

                if ($fullyReturned) {
                    $onlineOrder->update(['status' => 'returned']);
                    Activity::log('online_order.returned', "অর্ডার '{$onlineOrder->order_number}' সম্পূর্ণ রিটার্ন হয়েছে।", $onlineOrder, ['reason' => $data['reason'] ?? null]);
                }
            }

            $sale->setRelation('customer', $customer); // avoids a second query — already locked/fetched above; the memo/WhatsApp button needs the phone number

            return [
                'sale' => $sale,
                'returns' => $createdReturns,
                'exchange_sale' => $exchangeSale,
                'total_refund' => round($totalRefund, 2),
                // what actually happened to the money, not the original
                // (pre-shortfall-correction) estimate — see the due/cash
                // split above. An exchange settles entirely through its own
                // new sale's due/cash handling instead, so these are 0 there.
                'refund_due_portion' => $isExchange ? 0.0 : round($dueApplied, 2),
                'refund_cash_portion' => $isExchange ? 0.0 : round($cashOut, 2),
                'points_deducted' => $pointsDeducted,
            ];
        });

        return response()->json($result);
    }

    /**
     * D2 — how a refund of $amount (the part that is real money going back to the customer) splits between the cash
     * drawer and the bank/bKash balance: in the proportions the customer paid the bill. cash, cod and an exchange's
     * trade credit are "cash side" (as before); bKash, Nagad, gateway and bank are "bank side". A legacy bill with no
     * tender rows is judged by its payment_mode.
     *
     * @return array{0: float, 1: float} [cash, bank] — they add up to $amount
     */
    private function refundLegs(Sale $sale, float $amount): array
    {
        if ($amount <= 0) {
            return [round($amount, 2), 0.0];
        }
        $bankSide = ['bkash', 'nagad', 'gateway', 'bank', 'card'];
        if ($sale->payments->isEmpty()) {
            $bank = in_array($sale->payment_mode, ['bkash', 'nagad', 'bank', 'card'], true) ? $amount : 0.0;

            return [round($amount - $bank, 2), round($bank, 2)];
        }
        $tendered = (float) $sale->payments->sum('amount');
        if ($tendered <= 0) {
            return [round($amount, 2), 0.0];
        }
        $bank = round($amount * (float) $sale->payments->whereIn('method', $bankSide)->sum('amount') / $tendered, 2);

        return [round($amount - $bank, 2), $bank];
    }

    /**
     * Spreads a return's due/cash/bank totals over its lines in proportion to each line's refund; the last line takes
     * the rounding remainder so the three columns add up exactly to the totals.
     *
     * @return array<int, array{0: float, 1: float, 2: float}> per line: [due, cash, bank]
     */
    private function spreadLegs(array $rows, float $totalRefund, float $due, float $cash, float $bank): array
    {
        $out = [];
        $n = count($rows);
        foreach (array_values($rows) as $i => $row) {
            if ($i === $n - 1) {
                $out[] = [round($due, 2), round($cash, 2), round($bank, 2)];
                break;
            }
            $share = $totalRefund > 0 ? (float) $row['refund'] / $totalRefund : 0.0;
            $d = round($due * $share, 2);
            $c = round($cash * $share, 2);
            $b = round($bank * $share, 2);
            $out[] = [$d, $c, $b];
            $due -= $d;
            $cash -= $c;
            $bank -= $b;
        }

        return $out;
    }

    /**
     * What the customer actually tendered at checkout for this sale.
     * Legacy pre-split-payment sale (or a pure-credit sale): no SalePayment
     * rows exist at all, so `payment_mode` alone is the source of truth —
     * same branching as SaleReversal::reverse().
     */
    private function tenderedFor(Sale $sale): float
    {
        if ($sale->payments->isEmpty()) {
            return $sale->payment_mode === 'credit' ? 0.0 : (float) $sale->total;
        }

        return (float) $sale->payments->sum('amount');
    }

    /** Proportional refund: the per-unit price the customer actually paid for this line, after BOTH its own line discount and its share of the whole bill's overall discount — never today's price, never more than was actually paid. */
    private function lineRefundAndCost(SaleItem $item, Sale $sale, float $returnQty, float $alreadyReturned = 0.0): array
    {
        $lineTotal = (float) $item->price * (float) $item->qty - (float) $item->discount;
        $subtotal = (float) $sale->subtotal;
        $allocatedOverallDiscount = $subtotal > 0 ? (float) $sale->discount * ($lineTotal / $subtotal) : 0.0;
        $netPaidForLine = max(0, $lineTotal - $allocatedOverallDiscount);
        $perUnitNetPaid = (float) $item->qty > 0 ? $netPaidForLine / (float) $item->qty : 0.0;

        $refund = round($perUnitNetPaid * $returnQty, 2);

        // D1 (2026-11-29): the return that takes the LAST pieces of the line refunds exactly what is left of what the
        // customer paid for it, so the per-piece roundings of the earlier returns can never add up to more than was paid
        // (3 pieces of a 290.00 line refunded 96.67 x 3 = 290.01). Earlier returns keep their proportional amounts.
        if ($alreadyReturned > 0.0001 && $alreadyReturned + $returnQty >= (float) $item->qty - 0.0001) {
            $refundedSoFar = (float) SalesReturn::withoutGlobalScopes()->where('sale_item_id', $item->id)->sum('refund');
            $refund = max(0.0, round(round($netPaidForLine, 2) - $refundedSoFar, 2));
        }
        $cost = round((float) $item->cost * $returnQty, 2);

        return [$refund, $cost];
    }

    /**
     * Which Product/ProductVariant row in the RECEIVING shop's own catalog a
     * returned line's stock goes back into. Same shop it was sold at (the
     * overwhelming majority of returns, including every shop with no
     * branches at all): identical to the original sale_item's own
     * product_id/product_variant_id, unchanged. A sibling branch taking back
     * a sale made elsewhere: matched (barcode first, else name/size+color —
     * the same precedence CatalogSync/StockTransferController already use),
     * auto-created at stock 0 if the receiving branch has never carried this
     * product/variant before.
     *
     * @return array{0: Product, 1: ?ProductVariant}
     */
    private function resolveReceivingProductAndVariant(SaleItem $item, int $receivingShopId, bool $isCrossBranch): array
    {
        if (! $isCrossBranch) {
            $product = Product::whereKey($item->product_id)->lockForUpdate()->first();
            $variant = $item->product_variant_id ? ProductVariant::whereKey($item->product_variant_id)->lockForUpdate()->first() : null;

            return [$product, $variant];
        }

        $originalProduct = Product::withoutGlobalScopes()->whereKey($item->product_id)->first();
        if (! $originalProduct) {
            abort(422, 'মূল পণ্যটি আর খুঁজে পাওয়া যাচ্ছে না।');
        }

        $product = Product::withoutGlobalScopes()->where('shop_id', $receivingShopId)
            ->where(fn ($q) => filled($originalProduct->barcode)
                ? $q->where('barcode', $originalProduct->barcode)->orWhere('name', $originalProduct->name)
                : $q->where('name', $originalProduct->name))
            ->lockForUpdate()->first();

        if (! $product) {
            $product = Product::create([
                'shop_id' => $receivingShopId,
                'name' => $originalProduct->name, 'name_en' => $originalProduct->name_en,
                'emoji' => $originalProduct->emoji, 'barcode' => $originalProduct->barcode,
                'cost' => $originalProduct->cost, 'price' => $originalProduct->price,
                'sold_by_weight' => $originalProduct->sold_by_weight, 'weight_unit' => $originalProduct->weight_unit,
                'stock' => 0,
            ]);
        }

        $variant = null;
        if ($item->product_variant_id) {
            $originalVariant = ProductVariant::withoutGlobalScopes()->whereKey($item->product_variant_id)->first();
            if ($originalVariant) {
                $variant = ProductVariant::withoutGlobalScopes()->where('shop_id', $receivingShopId)->where('product_id', $product->id)
                    ->where(fn ($q) => filled($originalVariant->barcode)
                        ? $q->where('barcode', $originalVariant->barcode)->orWhere(fn ($q2) => $q2->where('size', $originalVariant->size)->where('color', $originalVariant->color))
                        : $q->where('size', $originalVariant->size)->where('color', $originalVariant->color))
                    ->lockForUpdate()->first();

                if (! $variant) {
                    $variant = ProductVariant::create([
                        'shop_id' => $receivingShopId, 'product_id' => $product->id,
                        'size' => $originalVariant->size, 'color' => $originalVariant->color, 'barcode' => $originalVariant->barcode,
                        'price' => $originalVariant->price, 'cost' => $originalVariant->cost,
                        'stock' => 0,
                    ]);
                }
            }
        }

        return [$product, $variant];
    }

    /**
     * The exchange's replacement item(s) become their own Sale, sale_type
     * 'exchange' — kept deliberately separate from PosController::
     * performCheckout (no BOGO/coupon/wholesale, no quotation, nothing that
     * could regress the real POS checkout path) since an exchange is always
     * a simple like-for-like swap at today's price, settled against the
     * return's own credit rather than a normal tender set.
     */
    private function createExchangeSale(array $data, int $shopId, ?int $userId, Shop $lockedShop, ?Customer $customer, float $credit, Sale $originalSale): Sale
    {
        $productIds = collect($data['new_items'])->pluck('product_id')->unique();
        $products = Product::whereIn('id', $productIds)->withCount('variants')->lockForUpdate()->get()->keyBy('id');

        $variantIds = collect($data['new_items'])->pluck('product_variant_id')->filter()->unique();
        $variants = $variantIds->isEmpty() ? collect() : ProductVariant::whereIn('id', $variantIds)->lockForUpdate()->get()->keyBy('id');

        $newTotal = 0.0;
        $newCost = 0.0;
        $lines = [];

        foreach ($data['new_items'] as $row) {
            $product = $products->get($row['product_id']);
            if (! $product) {
                abort(422, 'নতুন আইটেমের পণ্য খুঁজে পাওয়া যায়নি।');
            }

            $variant = null;
            $price = (float) $product->price;
            $cost = (float) $product->cost;
            $variantLabel = null;
            $qty = (float) $row['qty'];

            if (! empty($row['product_variant_id'])) {
                $variant = $variants->get($row['product_variant_id']);
                if (! $variant || $variant->product_id !== $product->id) {
                    abort(422, "এই ভ্যারিয়েন্টটি {$product->name}-এর জন্য সঠিক নয়।");
                }
                $price = $variant->effectivePrice();
                $cost = $variant->effectiveCost();
                $variantLabel = $variant->label();
                if ($variant->stock < $qty) {
                    abort(422, "পর্যাপ্ত স্টক নেই: {$product->name} ({$variantLabel})।");
                }
                $variant->applyStockDelta(-$qty);
                $product->applyStockDelta(-$qty);
            } else {
                if ($product->variants_count > 0) {
                    abort(422, "{$product->name}-এর জন্য একটা সাইজ/রং বাছাই করুন।");
                }
                if ($product->stock < $qty) {
                    abort(422, "পর্যাপ্ত স্টক নেই: {$product->name}।");
                }
                $product->applyStockDelta(-$qty);
            }

            $lineTotal = $price * $qty;
            $newTotal += $lineTotal;
            $newCost += $cost * $qty;

            $lines[] = [
                'product' => $product, 'variant' => $variant, 'variant_label' => $variantLabel,
                'qty' => $qty, 'price' => $price, 'cost' => $cost,
            ];
        }

        // Same shared counter POS checkout draws from (invoiceCounterShop() =
        // the main shop of the business). Using the branch's OWN counter here
        // handed the replacement bill a number the branch had already issued
        // through checkout -> UNIQUE(shop_id, invoice_no) -> HTTP 500 on every
        // exchange at a branch (caught by E2ESalesFlowsTest, 2026-11-25).
        $counterShop = $lockedShop->invoiceCounterShop();
        if ($counterShop->id === $lockedShop->id) {
            $counterShop = $lockedShop; // saved with the rest of the shop row by process()
        } else {
            $counterShop = Shop::whereKey($counterShop->id)->lockForUpdate()->first();
        }
        $counterShop->invoice_counter += 1;
        $invoiceNo = 'INV-'.$counterShop->invoice_counter;
        if ($counterShop !== $lockedShop) {
            $counterShop->save();
        }

        // clamped against the new items' own total — a discount can never
        // flip the new item(s) into a negative price
        $discount = round(min((float) ($data['new_items_discount'] ?? 0), $newTotal), 2);
        $newTotalAfterDiscount = round($newTotal - $discount, 2);

        // net_settlement > 0: customer must pay this much more; < 0: shop owes the customer this much back
        $netSettlement = round($newTotalAfterDiscount - $credit, 2);

        $tenderedExtra = 0.0;
        if ($netSettlement > 0) {
            $payments = collect($data['payments'] ?? []);
            $tenderedExtra = round((float) $payments->sum('amount'), 2);
            if ($tenderedExtra - $netSettlement > 0.01) {
                abort(422, 'পেমেন্টের পরিমাণ বাকি থাকা টাকার চেয়ে বেশি হতে পারবে না।');
            }
            $dueRemainder = round($netSettlement - $tenderedExtra, 2);
            if ($dueRemainder > 0.01 && $lockedShop->hasFeature('no_due_sales')) {
                abort(422, 'এই দোকানে বাকি রাখা বন্ধ — বাড়তি পুরো টাকা নিন।');
            }
            if ($dueRemainder > 0.01 && ! $customer) {
                abort(422, 'বাকি রাখতে হলে কাস্টমারের ফোন নম্বর দিন।');
            }
            foreach ($payments as $payment) {
                if ($payment['method'] === 'cash') {
                    $lockedShop->cash_balance = (float) $lockedShop->cash_balance + (float) $payment['amount'];
                } else {
                    $lockedShop->bank_balance = (float) $lockedShop->bank_balance + (float) $payment['amount'];
                }
            }
            if ($dueRemainder > 0.01 && $customer) {
                $customer->due = (float) $customer->due + $dueRemainder;
            }
            $paymentMode = $dueRemainder > 0.01 ? ($tenderedExtra > 0 ? 'split' : 'credit') : ($payments->count() > 1 ? 'split' : ($payments->first()['method'] ?? 'cash'));
        } elseif ($netSettlement < 0) {
            // shop owes the customer back — reduces their existing due first (if any), the rest paid out of cash, same preference as a plain refund
            $owed = abs($netSettlement);
            if ($customer && (float) $customer->due > 0) {
                $applied = min($owed, (float) $customer->due);
                $customer->due = (float) $customer->due - $applied;
                $owed -= $applied;
            }
            if ($owed > 0) {
                // D2: paid back the way the original bill was paid, like a plain refund
                [$owedCash, $owedBank] = $this->refundLegs($originalSale, round($owed, 2));
                $lockedShop->cash_balance = (float) $lockedShop->cash_balance - $owedCash;
                if ($owedBank != 0) {
                    $lockedShop->bank_balance = (float) $lockedShop->bank_balance - $owedBank;
                }
            }
            $paymentMode = 'cash';
        } else {
            $paymentMode = 'cash';
        }

        $exchangeSale = Sale::create([
            'shop_id' => $shopId,
            'customer_id' => $customer?->id,
            'user_id' => $userId,
            'invoice_no' => $invoiceNo,
            'date' => now()->toDateString(),
            'time' => now()->toTimeString(),
            'subtotal' => $newTotal,
            'discount' => $discount,
            'is_complimentary' => false,
            'service_charge' => 0,
            'vat' => 0,
            'total' => $newTotalAfterDiscount,
            'profit' => $newTotalAfterDiscount - $newCost,
            'payment_mode' => $paymentMode,
            'sale_type' => 'exchange',
        ]);

        foreach ($lines as $line) {
            SaleItem::create([
                'shop_id' => $shopId,
                'sale_id' => $exchangeSale->id,
                'product_id' => $line['product']->id,
                'product_variant_id' => $line['variant']?->id,
                'product_name' => $line['product']->name,
                'variant_label' => $line['variant_label'],
                'unit_factor' => 1,
                'qty' => $line['qty'],
                'price' => $line['price'],
                'discount' => 0,
                'cost' => $line['cost'],
            ]);
        }

        foreach (($data['payments'] ?? []) as $payment) {
            SalePayment::create([
                'shop_id' => $shopId,
                'sale_id' => $exchangeSale->id,
                'method' => $payment['method'],
                'amount' => $payment['amount'],
            ]);
        }

        // Confirmed real bug (see docs/FIX_PLAN.md Phase 3.1): $netSettlement
        // above is the correct NET figure, but until now it was only ever
        // used in memory to move cash/due — never persisted anywhere. Every
        // later read of this sale (invoice view, printed/WhatsApp memo, the
        // "split into installments" flow) recomputed due as a generic
        // `total - sum(payments)`, which — knowing nothing about the
        // trade-in — overstated it by exactly the credit amount. Recording
        // the credit as its own tender line (method=trade_credit, same
        // shape as any other SalePayment, so every existing sum(payments)
        // call site already handles it with zero special-casing) makes that
        // generic formula correct again with no other code needing to change.
        // min($credit, $newTotalAfterDiscount): only the portion of the
        // trade-in that was actually applied toward THIS sale's (discounted)
        // total counts here — if the traded-in item was worth more than the
        // new item(s), the excess is refunded/credited separately above, not
        // "spent" on this sale.
        $creditApplied = round(min($credit, $newTotalAfterDiscount), 2);
        if ($creditApplied > 0) {
            SalePayment::create([
                'shop_id' => $shopId,
                'sale_id' => $exchangeSale->id,
                'method' => 'trade_credit',
                'amount' => $creditApplied,
            ]);
        }

        // Not a DB column — set on the model purely so the memo can show the
        // price difference and what the customer actually paid/received,
        // without the frontend having to re-derive it from new_items_total
        // minus credit (which it can't do authoritatively anyway).
        $exchangeSale->net_settlement = $netSettlement;

        // An exchange isn't a new customer visit, and shouldn't earn fresh
        // loyalty points (see the points-deduction on the return side above)
        // — only money that genuinely changed hands beyond the swap itself
        // (a price top-up) counts toward total_spent.
        if ($customer && $netSettlement > 0) {
            $customer->total_spent = (float) $customer->total_spent + min($netSettlement, $tenderedExtra + max(0, $netSettlement - $tenderedExtra));
        }

        return $exchangeSale;
    }
}
