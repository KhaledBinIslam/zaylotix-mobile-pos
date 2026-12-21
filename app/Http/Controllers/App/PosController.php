<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\CheckoutRequest;
use App\Models\Customer;
use App\Models\GatewayPayment;
use App\Models\HeldCart;
use App\Models\PaymentGatewayCredential;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductColorBarcode;
use App\Models\ProductColorBarcodeAlias;
use App\Models\ProductSource;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Support\Activity;
use App\Support\BillingPreview;
use App\Support\PromotionEngine;
use App\Support\PaymentAccounts;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class PosController extends Controller
{
    /**
     * Above this many products, index() stops sending the whole catalog
     * as a page prop and switches to server-side search + a background
     * sync into the offline IndexedDB cache instead (see
     * useOfflineCatalog.js and docs/FIX_PLAN.md's scale-follow-up design
     * note). `config/pos.php` (env `POS_FULL_CATALOG_LIMIT`, default
     * 1500) — no real shop is anywhere near this today; it exists so a
     * future 10,000+ SKU pharmacy/superstore doesn't ship a multi-
     * megabyte JSON payload on every POS load, never to change behavior
     * for a normal-sized shop. A plain config value, not a class
     * constant, so it's tunable without a deploy and a test can exercise
     * the 'search' path against a small, fast-to-seed product count.
     */
    private static function fullCatalogLimit(): int
    {
        return (int) config('pos.full_catalog_limit');
    }

    public function index(Request $request)
    {
        $shop = Tenancy::shop();

        // Same check HomeController::index() already had — needed here too
        // now that POS, not Home, is the default post-login landing page
        // (see DefaultLandingRoute) for anyone who can reach it. Without
        // this, a brand-new owner would land straight on POS and skip the
        // first-run wizard entirely just by never passing through Home.
        if (Auth::guard('web')->user()?->role === 'owner' && ! $shop?->onboarded_at) {
            return redirect()->route('app.onboarding');
        }

        // a restaurant-type shop's real "sell" screen is the Tables/order
        // flow (table + takeaway/delivery channel + KOT) — this plain
        // product-only checkout has none of that and is the wrong screen
        // for that business type. The sidebar/mobile-nav links already
        // route around this normally; this is a server-side backstop for
        // any other way here (a bookmark, a stale link, browser back) so a
        // restaurant shop can never actually land on it.
        //
        // Deliberately checks the shop's actual business type, NOT the
        // restaurant_tables feature flag — a flag can be granted to a
        // non-restaurant shop (e.g. the flagship demo, seeded with every
        // feature to showcase the platform) without making it a restaurant,
        // and that mismatch previously sent a grocery shop's cashier here
        // instead of the normal product checkout, breaking "add to cart"
        // entirely for that account. See Shop::isRestaurant().
        if ($shop->isRestaurant()) {
            return redirect()->route('app.restaurant.tables.index');
        }

        $relations = self::catalogRelations($shop);

        // Scale guard — see fullCatalogLimit()'s own docblock above.
        // Below it: byte-identical to this app's original behavior, just
        // with two new props added (catalogMode/productCount) that the
        // frontend doesn't act on yet for a 'full' shop. Above it: no
        // products are sent at all — the cashier searches instead (see
        // search() below) and useOfflineCatalog.js's background sync
        // keeps offline search/sale working the same way it always has.
        $productCount = Product::count();
        $catalogMode = $productCount > self::fullCatalogLimit() ? 'search' : 'full';

        $products = $catalogMode === 'full'
            ? self::hideCost(Product::with($relations)->orderByDesc('id')->get())
            : [];

        $categories = ProductCategory::orderBy('name')->get();

        // an open quotation being converted to a real sale — the cart is
        // prefilled client-side from this, but the actual stock/money
        // movement still only ever happens through the normal checkout()
        // below, never here
        $quotation = null;
        if ($request->filled('quotation')) {
            // an expired-but-still-open quote is never prefilled — matches
            // the hard block in performCheckout() below (see its own
            // comment); checked here too so the cashier gets a clean "not
            // found" instead of a cart that then fails at checkout
            $quotation = Quotation::with('items')->where('status', 'open')
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()->startOfDay()))
                ->find($request->get('quotation'));
        }

        // clothing shops get a category -> product -> color/size flow tuned
        // for that vertical (see Clothing/Pos.vue's docblock); every other
        // business type keeps the shared screen unchanged — same props,
        // same checkout/barcode endpoints either way, only the component differs
        $component = $shop->businessType?->slug === 'clothing' ? 'App/Clothing/Pos' : 'App/Pos/Index';

        return Inertia::render($component, [
            'products' => $products,
            'categories' => $categories,
            'catalogMode' => $catalogMode,
            'productCount' => $productCount,
            'salesMode' => $shop->sales_mode,
            // full cart_data isn't needed until actually resumed — this list
            // is just enough to show a picker (label + how long it's been held)
            'heldCarts' => HeldCart::orderByDesc('id')->get(['id', 'label', 'cart_data', 'created_at'])
                ->map(fn ($h) => [
                    'id' => $h->id, 'label' => $h->label, 'created_at' => $h->created_at->diffForHumans(),
                    // who the cart was for and how many pieces — so the cashier can tell two held carts apart at a glance
                    'who' => trim(($h->cart_data['customer_name'] ?? '').' '.($h->cart_data['customer_phone'] ?? '')),
                    'pieces' => (int) collect($h->cart_data['cart'] ?? [])->sum(fn ($l) => (float) ($l['qty'] ?? 0)),
                ]),
            'prefillQuotation' => $quotation,
            // just which providers are usable — never the credentials
            // themselves, so this is safe to expose to a cashier session
            // too (they're the ones actually running checkout)
            'activeGatewayProviders' => PaymentGatewayCredential::where('shop_id', $shop->id)->where('is_active', true)->pluck('provider'),
            // feature discount_limit: this login's own cap (null = owner, no cap). The key is absent for every other shop.
            // feature payment_accounts: this branch's accounts, so the cashier can pick which bKash/bank account a payment went to (absent for every other shop)
            ...($shop->hasFeature('payment_accounts') ? ['paymentAccounts' => \App\Models\PaymentAccount::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'method', 'name', 'number'])] : []),
            ...($shop->hasFeature('discount_limit') ? ['discountLimit' => $request->user()?->role === 'owner' ? null : (float) ($request->user()?->max_discount_percent ?? 0)] : []),
        ]);
    }

    /**
     * The exact relation set every POS product payload carries — shared by
     * index() (full-catalog mode), search(), and catalogSyncChunk(), so a
     * product found through search/background-sync always has the same
     * shape as one that arrived via the full catalog, and add-to-cart/IMEI
     * picker/pack-size pricing/batch display behave identically either way.
     */
    private static function catalogRelations(Shop $shop): array
    {
        // colorBarcodes: docs/ARTICLE_SERIES_PLAN.md §9's "tier 2" scan match
        // — included unconditionally (cheap, a handful of rows per product at
        // most) so a color-level scan resolves from the already-loaded
        // catalog without a round trip, same as variants' own barcodes do
        $relations = ['category', 'unit', 'productUnits.unit', 'variants', 'colorBarcodes'];
        // in-stock IMEIs, only for a shop that actually tracks them — a
        // cashier picking from a list of real in-stock units beats typing a
        // 15-digit number from memory/the box, which is exactly what the
        // old plain free-text field forced. Omitted entirely (relation
        // simply absent from the payload) for every other business type.
        if ($shop->hasFeature('serial_tracking')) {
            $relations['serials'] = fn ($q) => $q->available()->select('id', 'product_id', 'imei', 'warranty_expiry');
        }
        // soonest-expiring batch still in stock — same relation Stock/Index
        // already uses (ProductController::index), just surfaced here too
        // so a pharmacy cashier can see/warn about it without leaving POS.
        // FEFO already picks the actual batch automatically at checkout
        // (BatchStock::deduct); this is purely visibility.
        if ($shop->hasFeature('batch_tracking')) {
            $relations[] = 'nearestBatch';
        }
        // Part 1 (source_lines) — each variant's (and a plain product's
        // own) supplier/brand lots, so the barcode scan and the
        // auto-pick/picker logic (Pos/Index.vue, useOfflineCatalog's
        // full-catalog cache) never need a round trip
        if ($shop->hasFeature('source_lines')) {
            $relations['variants.sources'] = fn ($q) => $q->with(['supplier:id,name', 'brand:id,name']);
            $relations['sources'] = fn ($q) => $q->with(['supplier:id,name', 'brand:id,name']);
        }

        return $relations;
    }

    /**
     * Real, confirmed leak found while fixing docs/FIX_PLAN.md's
     * "price/stock missing during order/sale" ticket (its own rule #2:
     * cost price must never reach a cashier) — `Product::with(...)->get()`
     * with no column select sends every column, `cost` included, and
     * Product has no `$hidden` for it (Stock/Reports/ServiceTicket/More
     * legitimately need it elsewhere, so it can't be hidden on the model
     * itself). Grep-confirmed neither Pos/Index.vue, Clothing/Pos.vue, nor
     * Restaurant/Order.vue ever reads `.cost` for display — Order.vue
     * stores it on a local cart-line object but never shows or sends it
     * (TableOrderController::addItem() only takes product_id/qty) — so
     * this is strictly a visibility fix, nothing downstream breaks.
     * `makeHidden` only affects array/JSON serialization, never PHP-side
     * access, so every other use of `$product->cost` elsewhere is untouched.
     */
    /**
     * Columns the POS screen never reads, kept out of the payload.
     *
     * This page ships the whole catalogue and re-fetches it on a timer,
     * so every byte is paid for again and again: measured at Baby Park,
     * 311 KB a tick, of which 229 KB is 780 variant rows at ~300 bytes
     * each — a third of that being timestamps and foreign keys nothing
     * on screen looks at. Khaled: "SITE SLOW MARTECHE".
     *
     * Grep-confirmed unused by Pos/Index.vue and Clothing/Pos.vue before
     * removing each one. `reorder_point` IS read (the low-stock badge)
     * and stays; the only `created_at` either page touches belongs to a
     * held cart, not a product.
     *
     * makeHidden only affects serialization, never PHP-side access, so
     * nothing server-side changes behaviour.
     */
    private const UNUSED_BY_POS = ['shop_id', 'photo_path', 'deleted_at', 'updated_at', 'created_at'];

    private static function hideCost($products)
    {
        // relationLoaded() guards, not `?->`: a null-safe call does NOT
        // stop Eloquent from lazy-loading the relation first. Measured at
        // Baby Park (2,002 sizes, source_lines off so nothing was eager-
        // loaded): every POS open ran ~2,200 queries / 1.3 s, one
        // `product_sources` SELECT per size, just to hide a cost on rows
        // that were never going to be sent. Only rows catalogRelations()
        // actually loaded can carry a cost to hide.
        return $products->each(function ($p) {
            $p->makeHidden(array_merge(['cost'], self::UNUSED_BY_POS));
            if ($p->relationLoaded('variants')) {
                $p->variants->each(function ($v) {
                    $v->makeHidden(array_merge(['cost'], self::UNUSED_BY_POS));
                    if ($v->relationLoaded('sources')) {
                        $v->sources->each(fn ($s) => $s->makeHidden(['cost']));
                    }
                });
            }
            if ($p->relationLoaded('sources')) {
                $p->sources->each(fn ($s) => $s->makeHidden(['cost']));
            }
        });
    }

    /**
     * Part 1 (source_lines) — which supplier/brand LOT a checkout line
     * actually depletes. `$available` is already stock-filtered and
     * id-ordered at load time; `$remaining` is the LIVE per-lot stock
     * left after earlier lines in this same cart (so two lines of the
     * same lot in one cart can't both "see" its original stock).
     *
     * - No lots exist at all for this product/variant → null: the caller
     *   falls straight through to the mirror price/cost, unchanged.
     * - An explicit pick (scanned that lot's own barcode, or tapped the
     *   picker) is honored exactly — never silently swapped for another
     *   lot — and rejected if it doesn't belong here or has run out.
     * - No explicit pick: auto-resolves to the OLDEST lot that still has
     *   stock in this cart (FIFO) — the same rule whether every
     *   remaining lot happens to share one price (the spec's "add
     *   directly, no question") or prices genuinely differ (the
     *   frontend's tiny picker is a UX nicety built from this exact
     *   lot list; if it's skipped for any reason, checkout still
     *   succeeds deterministically rather than blocking the sale).
     *
     * One cart LINE always resolves to exactly ONE lot — it never spills
     * the remainder onto a second lot (that would silently blend two
     * different real costs into one sale_item row). A line whose qty
     * genuinely spans two lots' stock is rejected with a message telling
     * the cashier to split it into two cart lines instead — the same
     * "more than one line for the same variant" pattern this cart
     * already supports (e.g. a box + loose pieces of one product).
     */
    private static function resolveCheckoutSource($available, $remaining, ?int $explicitId, float $qty, string $productName, ?string $variantLabel): ?ProductSource
    {
        if ($available->isEmpty()) {
            return null;
        }

        $withStock = $available->filter(fn ($s) => ($remaining[$s->id] ?? 0) > 0);
        $label = $variantLabel ? "{$productName} ({$variantLabel})" : $productName;

        if ($explicitId) {
            $picked = $withStock->firstWhere('id', $explicitId);
            if (! $picked) {
                abort(422, "{$label}-এর বাছাই করা সোর্সটি আর স্টকে নেই — তালিকা রিলোড করে আবার চেষ্টা করুন।");
            }
        } else {
            $picked = $withStock->first(); // oldest (lowest id) with stock remaining — FIFO
            if (! $picked) {
                return null; // no lot has stock — the ordinary mirror-stock check just below reports the shortfall
            }
        }

        if (($remaining[$picked->id] ?? 0) < $qty) {
            $who = $picked->supplier?->name ?? 'Nil';
            abort(422, "{$label} — {$who}-এর লটে আছে {$remaining[$picked->id]}, লাগবে {$qty}। একই পণ্যের দুই উৎস থেকে কিনতে কার্টে আলাদা লাইনে দিন।");
        }

        return $picked;
    }

    /**
     * Live typed-ahead search for a shop over the configured catalog limit — the
     * cashier's replacement for filtering an in-memory list that no
     * longer exists client-side once index() stops sending it. Same
     * search columns as ProductController::index()'s Stock-page search,
     * same relation shape as this controller's own index() always sent,
     * so everything downstream of "found a product" works identically to
     * the full-catalog path. Capped at 50 — a cashier scans a search
     * result, never paginates it.
     */
    public function search(Request $request)
    {
        $shop = Tenancy::shop();
        $q = trim((string) $request->get('q', ''));
        $categoryId = $request->get('category_id');

        $base = Product::with(self::catalogRelations($shop))
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->orderByDesc('id');

        // ধাপ ২ (docs/FIX_PLAN.md) — normalized match + typo/phonetic
        // "did you mean" fallback, shared with ProductController::search()
        $products = $q !== '' && \App\Support\ArticleSearch::on()
            ? $base->whereIn('id', \App\Support\ArticleSearch::ids([Tenancy::id()], $q))->limit(50)->get()
            : \App\Support\ProductSearch::run($base, $q, 50);

        return response()->json(['products' => self::hideCost($products)]);
    }

    /**
     * Background full-catalog sync for the offline cache (see
     * useOfflineCatalog.js) — only reachable for a shop actually over the
     * configured catalog limit; a normal shop never calls or needs this.
     * Cursor-paginated by id descending (same order index()/search() use)
     * rather than offset pagination, specifically so the repeated chunk
     * calls this makes can never skip or repeat a row if a product is
     * created/deleted mid-sync the way an offset page could.
     */
    public function catalogSyncChunk(Request $request)
    {
        $shop = Tenancy::shop();
        abort_unless(Product::count() > self::fullCatalogLimit(), 403);

        $afterId = $request->get('after_id');
        $chunkSize = (int) config('pos.catalog_sync_chunk_size');

        $products = self::hideCost(Product::with(self::catalogRelations($shop))
            ->when($afterId, fn ($query) => $query->where('id', '<', $afterId))
            ->orderByDesc('id')
            ->limit($chunkSize)
            ->get());

        return response()->json([
            'products' => $products,
            // A full chunk might have more behind it; a short one (fewer
            // rows than asked for) means this was the last page — null
            // tells the frontend to stop, instead of one wasted empty
            // round trip to find that out.
            'next_after_id' => $products->count() === $chunkSize ? $products->last()->id : null,
        ]);
    }

    /**
     * Create a sale atomically: lock every line's product row (consistent
     * ascending id order to avoid deadlocks under concurrent checkouts),
     * verify stock, decrement it, snapshot prices/costs onto sale_items,
     * update the customer ledger, and bump the shop's cash/bank balance —
     * all inside one transaction so a mid-way failure never leaves stock
     * decremented without a recorded sale, or a sale without stock movement.
     *
     * Each line may optionally name a `product_unit_id` (a pack size like
     * "box" or "strip" — see product_units table) instead of the product's
     * base unit. The price and cost are always resolved server-side from
     * that pack's own price and its factor × base cost — never trusted from
     * the client — and stock is always decremented in base units (qty × factor)
     * so a sale of "1 box" and a sale of "100 pieces" leave stock identical.
     */
    public function checkout(CheckoutRequest $request)
    {
        $shopId = Tenancy::id();
        $userId = Auth::guard('web')->id() ?? Auth::guard('sanctum')->id();
        $data = $request->validated();

        // Permission-gated stock override (see CheckoutRequest's own
        // comment on allow_oversell) — stripped here, before performCheckout
        // ever sees it, for anyone without the 'oversell' permission (the
        // owner always has it; a cashier only if explicitly granted — see
        // config/staff_permissions.php), so a tampered cart payload from an
        // ungranted session can never force an oversell.
        if (! (Auth::guard('web')->user()?->hasPermission('oversell'))) {
            foreach ($data['items'] as &$item) {
                unset($item['allow_oversell']);
            }
            unset($item);
        }

        // Real bug: an offline sale queued under one shop (classic
        // trigger — an admin reusing one browser across impersonation
        // sessions for different shops) could sit in the browser's
        // IndexedDB past that session ending, then get replayed later
        // under a DIFFERENT shop's session. Every product_id in it
        // genuinely doesn't exist under the new tenant scope, so the old
        // code gave a misleading generic "product not found" for every
        // line — no signal that the real problem was a wrong shop, not a
        // missing product, and retrying forever repeated the identical
        // failure. A client built after this fix always sends its own
        // shop_id, so a mismatch is caught HERE, before the product
        // lookup even runs, with an unambiguous message naming the shop
        // it was really queued for. An older cached client/already-queued
        // entry with no shop_id simply skips this check — never worse
        // than before.
        if (! empty($data['shop_id']) && (int) $data['shop_id'] !== $shopId) {
            if (! empty($data['offline_replay'])) {
                Log::warning('Offline sync replay rejected: shop mismatch', [
                    'current_shop_id' => $shopId,
                    'queued_shop_id' => $data['shop_id'],
                    'client_uuid' => $data['client_uuid'] ?? null,
                ]);
            }

            return response()->json([
                'message' => 'এই বিলটি অন্য একটি দোকানের জন্য সারিবদ্ধ হয়েছিল'.(! empty($data['shop_name']) ? " ({$data['shop_name']})" : '').' — এই দোকানের সেশনে সিঙ্ক করা যাবে না। সঠিক দোকানে লগইন/ইমপারসোনেট করে আবার চেষ্টা করুন, অথবা এই বিলটি বাতিল করুন।',
                'shop_mismatch' => true,
                'queued_for_shop_name' => $data['shop_name'] ?? null,
            ], 409);
        }

        // Diagnostic-only (not business logic — never changes what's
        // returned): a sync replay that gets rejected (stock ran out,
        // validation, anything performCheckout() throws) used to leave NO
        // trace in the server log at all, since a deliberate abort()/422 is
        // never reported the way a real crash is. Reported live ("1 sale(s)
        // failed to sync" with nothing matching in storage/logs/laravel.log)
        // — this exists so the NEXT occurrence actually leaves something to
        // read instead of another silent dead end.
        if (! empty($data['offline_replay'])) {
            try {
                $sale = self::performCheckout($data, $shopId, $userId);
            } catch (\Throwable $e) {
                Log::warning('Offline sync replay rejected at checkout', [
                    'shop_id' => $shopId,
                    'client_uuid' => $data['client_uuid'] ?? null,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                    'response_body' => $e instanceof \Illuminate\Http\Exceptions\HttpResponseException
                        ? $e->getResponse()->getContent()
                        : null,
                ]);
                throw $e;
            }

            // a replayed offline sale is as real as a live one — the owner
            // hears about both or the branch totals and the bell disagree
            \App\Support\SaleNotifier::afterCheckout($sale);

            return response()->json(['sale' => $sale]);
        }

        $sale = self::performCheckout($data, $shopId, $userId);

        // AFTER the transaction has committed, and never inside
        // performCheckout() itself — BillingPreview/GatewayPricePreview
        // run that and roll it back, and a preview must not email anyone
        \App\Support\SaleNotifier::afterCheckout($sale);

        return response()->json(['sale' => $sale]);
    }

    /**
     * Reported bug: the billing popup computed its own displayed total
     * client-side (manual discount only — never a coupon's or redeemed
     * loyalty points' discount), so it tendered a higher amount than the
     * server's real, lower, post-coupon total and tripped checkout's own
     * "payment exceeds total" guard. The client now calls this whenever the
     * coupon code or redeemed-points value changes, and uses the returned
     * figures to display/tender from instead of recomputing them itself —
     * see BillingPreview's own docblock for why this can never drift from
     * what checkout() actually charges.
     */
    public function billingPreview(CheckoutRequest $request)
    {
        $shopId = Tenancy::id();
        $userId = Auth::guard('web')->id() ?? Auth::guard('sanctum')->id();
        $breakdown = BillingPreview::compute($request->validated(), $shopId, $userId);

        return response()->json($breakdown);
    }

    /**
     * An offline sale the cashier deliberately gives up on resolving (see
     * the failed-queue resolution sheet, AppLayout.vue) — this never
     * reached performCheckout(), so there's no Sale row to void; this is
     * purely a best-effort audit trail of a bill that existed and was
     * knowingly abandoned, logged against whichever shop is CURRENTLY
     * live (the queuing shop, if different — see the shop-mismatch
     * check in checkout() — may no longer even be this session's tenant).
     */
    public function discardOffline(Request $request)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'payload' => ['nullable', 'array'],
        ]);

        Activity::log(
            'pos.offlineSaleDiscarded',
            'একটি সিঙ্ক-ব্যর্থ অফলাইন বিল বাতিল করা হয়েছে।'.(! empty($data['reason']) ? ' কারণ: '.$data['reason'] : ''),
            null,
            ['reason' => $data['reason'] ?? null, 'payload' => $data['payload'] ?? null],
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Baby Park: "sell korte caile kono product na thakleo product sell
     * korar bebosta koro, product tule article tule" — a one-off item that
     * isn't in the catalog yet, sold by typing its name and price on the
     * spot instead of leaving POS to build it in Stock first. This is a
     * REAL product, created through the exact same model every other
     * product uses (not a bypass of checkout's stock/pricing machinery) —
     * stock is set to exactly the quantity being sold, so the normal
     * checkout flow right after this simply sells it down to zero, same as
     * any other item, and it's left behind in Stock afterward if more of it
     * ever comes in. Gated the same as creating any other product
     * (`perm:stock`, see routes/web.php) — never reachable by a cashier
     * who couldn't already add a product from the Stock page.
     */
    public function quickItem(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'qty' => ['nullable', 'numeric', 'min:0.001'],
        ]);
        $qty = $data['qty'] ?? 1;

        $product = Product::create([
            'shop_id' => Tenancy::id(),
            'name' => $data['name'],
            'name_en' => $data['name'],
            'emoji' => '📦',
            // cost unknown for a never-catalogued item — left equal to
            // price (zero profit shown) rather than guessed, same as the
            // honest default Khaled already corrects by hand in Stock
            // whenever a real cost becomes known
            'cost' => $data['price'],
            'price' => $data['price'],
            'stock' => $qty,
        ]);

        Activity::log(
            'pos.quickItemCreated',
            "POS থেকে সরাসরি নতুন আইটেম তৈরি হয়েছে: {$product->name} (৳{$data['price']})",
            $product,
            ['price' => $data['price'], 'qty' => $qty],
        );

        return response()->json(['product' => self::hideCost(collect([$product]))->first()]);
    }

    /**
     * Reported gap: a combo BOGO's free reward item never showed up unless
     * the cashier already knew to add it themselves. Cheap, read-only (no
     * locks, no transaction) — called on every cart change, unlike
     * billingPreview() above which only runs the full checkout-pricing
     * simulation when a coupon/redeem is actually active.
     */
    public function bogoSuggestions(Request $request)
    {
        $shop = Tenancy::shop();
        if (! $shop?->hasFeature('promotions')) {
            return response()->json(['suggestions' => []]);
        }

        $items = $request->validate([
            'items' => ['required', 'array'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.product_unit_id' => ['nullable', 'integer'],
            'items.*.product_variant_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric'],
        ])['items'];

        return response()->json(['suggestions' => PromotionEngine::suggestMissingBogoItems($items)]);
    }

    /**
     * The one place a real Sale gets created from a priced cart — shared by
     * the normal authenticated checkout() above and GatewayWebhookController,
     * which calls this the instant a payment-gateway webhook confirms money
     * genuinely arrived (never on the strength of a browser redirect alone).
     * Everything here is byte-for-byte what checkout() always did; this is a
     * pure extraction, not a behavior change, specifically so the two
     * callers can never compute a sale differently from each other.
     *
     * @param  array<int,array{method:string,amount:float}>|null  $forcedPayments  when given, replaces $data['payments'] entirely — used by the gateway webhook path, where the "payment" is the gateway capture itself, never a client-submitted tender.
     * @param  bool  $autoCoverTotal  used only by GatewayCheckoutController's price preview (see App\Support\Gateways\GatewayPricePreview) — skips the tendered/due-remainder checks entirely and synthesizes a single payment covering the total exactly, since the whole point of that call is to run this same pricing/stock-validation logic and then roll it back just to learn what the total actually is, before a real payment exists to attach.
     */
    public static function performCheckout(array $data, int $shopId, ?int $userId, ?array $forcedPayments = null, bool $autoCoverTotal = false): Sale
    {
        return DB::transaction(function () use ($data, $shopId, $userId, $forcedPayments, $autoCoverTotal) {
            $shop = Shop::whereKey($shopId)->lockForUpdate()->first();

            // A warehouse branch is stock-only, and a Head Office root shop
            // is central-accounting-only — neither ever rings up a customer
            // sale itself (Khaled's explicit ask for both). Enforced HERE,
            // not just in checkout() above it — a real gap an isolation
            // audit caught: the payment-gateway webhook path and its own
            // checkout-initiation route both call performCheckout()
            // directly and would otherwise skip this guard entirely.
            abort_if($shop?->is_warehouse, 422, 'এটি একটি ওয়্যারহাউজ — এখান থেকে সরাসরি বিক্রি করা যায় না, শুধু স্টক ট্রান্সফার করা যায়।');
            abort_if($shop?->is_head_office, 422, 'এটি হেড অফিস — এখান থেকে সরাসরি বিক্রি করা যায় না, শাখা থেকে বিক্রি করুন।');

            // Idempotency: a client-generated UUID identifies "this one
            // checkout attempt" across retries. Without it, the offline
            // queue's replay-on-reconnect (or a lost response on a normal
            // online checkout whose request still reached the server) would
            // resubmit an already-committed sale — double-selling and
            // double-decrementing stock. The shop row is already locked
            // above, so this check and the eventual Sale::create() below can
            // never race each other for the same shop; a replay with the
            // same uuid just gets back the sale that already exists.
            if (! empty($data['client_uuid'])) {
                $existing = Sale::where('client_uuid', $data['client_uuid'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            // this checkout is converting an open quotation — locked and
            // re-checked here (not just once at page-load) so a double-tap
            // or a second tab can't convert the same quote into two sales
            $quotation = null;
            $quotedNetUnitByProduct = [];
            if (! empty($data['quotation_id'])) {
                if (! $shop->hasFeature('quotations')) {
                    abort(422, 'কোটেশন ফিচারটি চালু নেই।');
                }
                $quotation = Quotation::whereKey($data['quotation_id'])->lockForUpdate()->with('items')->first();
                if (! $quotation || $quotation->status !== 'open') {
                    abort(422, 'এই কোটেশনটি ইতিমধ্যে বিক্রয়ে রূপান্তরিত বা বাতিল হয়ে গেছে।');
                }
                // Confirmed bug (see docs/FIX_PLAN.md Phase 6): valid_until
                // was stored and displayed but never actually checked
                // anywhere — an expired-but-still-open quote could be
                // converted with no warning. Date-only comparison (not
                // isPast(), which would treat "valid until today" as
                // already expired from midnight) — a quote is good through
                // the end of its valid_until date.
                if ($quotation->valid_until && $quotation->valid_until->lt(now()->startOfDay())) {
                    abort(422, 'এই কোটেশনের মেয়াদ শেষ হয়ে গেছে।');
                }
                // Confirmed gap: the quoted price was only ever honored by a
                // client-side compensating discount the cashier could edit
                // or bypass — nothing server-side actually capped what the
                // customer pays at the price they were quoted. Net per-unit
                // price (the quote's own line discount folded in), so a
                // quote that already included a discount is still fully
                // honored, not just its headline price.
                foreach ($quotation->items as $qi) {
                    if (! $qi->product_id || (float) $qi->qty <= 0) {
                        continue;
                    }
                    $netUnit = ((float) $qi->price * (float) $qi->qty - (float) $qi->discount) / (float) $qi->qty;
                    $quotedNetUnitByProduct[$qi->product_id] = isset($quotedNetUnitByProduct[$qi->product_id])
                        ? min($quotedNetUnitByProduct[$qi->product_id], $netUnit)
                        : $netUnit;
                }
            }

            $productIds = collect($data['items'])->pluck('product_id')->unique()->sort()->values();

            // Set only by the offline-sync replay path (useOfflineSync.js),
            // never a live checkout — a genuinely-queued sale rung up
            // before its product was later deleted should still be able
            // to sync (the sale really happened); a fresh/live attempt to
            // sell something the shop has since discontinued should not.
            $allowTrashedProducts = ! empty($data['offline_replay']);
            $productsQuery = fn () => $allowTrashedProducts ? Product::withTrashed() : Product::query();

            // whole-cart toggle, not per-line — a product with no
            // wholesale_price of its own just always sells at its normal
            // price regardless of this flag. Computed here (not just once
            // at the pricing loop below) so priceTiers only gets eager-
            // loaded for a shop that can actually use them.
            $isWholesale = $shop->hasFeature('wholesale_pricing') && ($data['sale_type'] ?? 'retail') === 'wholesale';
            $tiersOn = $isWholesale && $shop->hasFeature('wholesale_tiers');

            // New Valance (feature shoe_quick) only: a late-entered sale's date, and the shared (pooled) stock locked BEFORE the sufficiency
            // check below, so two counters selling the last pair of one colour x size cannot both pass it. Both are null for every other shop.
            $shoeQuick = $shop->hasFeature('shoe_quick');
            $soldAt = $shoeQuick ? self::shoeSoldAt($data, $userId) : null;
            $freePrice = $shoeQuick && $shop->hasFeature('shoe_free_price');
            $pooledStock = $shoeQuick ? self::shoeLockPooledStock($productIds, collect($data['items'])->pluck('product_variant_id')->filter()->unique()) : null;

            $products = $productsQuery()->whereIn('id', $productIds)
                ->withCount('variants')
                ->when($tiersOn, fn ($query) => $query->with('priceTiers'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Offline-sync recovery: a product_id that's missing outright
            // (soft-deleted and not covered above, or — the actual root
            // cause behind the reported bug — simply never existed under
            // THIS shop's id space because the entry was queued under a
            // different one) can sometimes still be matched by its
            // barcode snapshot. Scoped to this same tenant via the normal
            // query above, so this can never pull in a different shop's
            // product under a mismatched id; it only helps when the
            // genuinely-right product for this shop happens to carry a
            // different id than the client remembered (e.g. the original
            // row really was deleted and recreated).
            $missingIds = $productIds->diff($products->keys());
            if ($missingIds->isNotEmpty()) {
                $barcodeByMissingId = collect($data['items'])
                    ->filter(fn ($item) => $missingIds->contains($item['product_id']) && ! empty($item['product_barcode']))
                    ->pluck('product_barcode', 'product_id');

                if ($barcodeByMissingId->isNotEmpty()) {
                    $byBarcode = $productsQuery()->whereIn('barcode', $barcodeByMissingId->unique()->values())
                        ->withCount('variants')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('barcode');

                    // Rewrite the item's own product_id to the resolved
                    // product's REAL id (not left as the original missing
                    // one) — every later lookup in this method ($products,
                    // $stockRemaining, $sellableRemaining, ...) is keyed by
                    // a product's actual ->id, so the resolved product must
                    // be stored under that same key, not the stale id the
                    // client remembered.
                    foreach ($data['items'] as $index => &$item) {
                        $barcode = $barcodeByMissingId->get($item['product_id']);
                        if ($barcode !== null && $byBarcode->has($barcode)) {
                            $resolved = $byBarcode->get($barcode);
                            $products->put($resolved->id, $resolved);
                            $item['product_id'] = $resolved->id;
                        }
                    }
                    unset($item);
                    $productIds = collect($data['items'])->pluck('product_id')->unique()->sort()->values();
                }
            }

            // Collected upfront, all at once — rather than aborting on the
            // FIRST missing product the way every other per-line check
            // below still does — specifically so a cart with more than one
            // problem item can be reported (and resolved) in one pass
            // instead of a frustrating one-at-a-time retry loop. Every
            // OTHER validation (stock, unit/variant mismatch, qty) is
            // unchanged and still fails fast on the first offender, same
            // as before this fix.
            $stillMissing = $productIds->diff($products->keys());
            if ($stillMissing->isNotEmpty()) {
                $nameByProductId = collect($data['items'])->pluck('product_name', 'product_id');
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => 'কিছু পণ্য পাওয়া যায়নি। নিচের প্রতিটি সমস্যা আলাদাভাবে সমাধান করুন।',
                    'problem_items' => $stillMissing->map(fn ($id) => [
                        'product_id' => $id,
                        'product_name' => $nameByProductId->get($id) ?: null,
                    ])->values(),
                ], 422));
            }

            $unitIds = collect($data['items'])->pluck('product_unit_id')->filter()->unique();
            $productUnits = $unitIds->isEmpty()
                ? collect()
                : ProductUnit::whereIn('id', $unitIds)->with('unit')->get()->keyBy('id');

            // Variants (size/color) have their own independent stock, unlike
            // product_units — lock them too so a variant's stock can't be
            // oversold by a concurrent checkout any more than the product
            // itself can.
            $variantIds = collect($data['items'])->pluck('product_variant_id')->filter()->unique();
            $productVariants = $variantIds->isEmpty()
                ? collect()
                : ProductVariant::whereIn('id', $variantIds)->lockForUpdate()->get()->keyBy('id');

            // Part 1 (source_lines) — every supplier/brand lot that could
            // possibly be sold by this cart, loaded and locked up front:
            // every lot on each variant in the cart, plus every lot on
            // each plain (variantless) product in the cart. Grouped so
            // the per-item loop below can find "this variant/product's
            // lots" without a query per line, and keyed by id for the
            // FIFO-remaining-stock tracking the same loop also needs.
            $sourcesOn = $shop->hasFeature('source_lines');
            $sourcesByVariant = collect();
            $sourcesByProduct = collect();
            if ($sourcesOn) {
                if ($variantIds->isNotEmpty()) {
                    // NOT stock-filtered here — a zero-stock lot must still
                    // be reachable by an explicit pick (so it can be
                    // correctly REFUSED, not silently ignored as if it
                    // never existed); stock>0 filtering happens via
                    // $sourceStockRemaining below instead
                    $sourcesByVariant = ProductSource::whereIn('product_variant_id', $variantIds)
                        ->orderBy('id')->lockForUpdate()->get()->groupBy('product_variant_id');
                }
                $sourcesByProduct = ProductSource::whereIn('product_id', $productIds)->whereNull('product_variant_id')
                    ->orderBy('id')->lockForUpdate()->get()->groupBy('product_id');
            }
            // remaining stock per lot, decremented as cart lines are
            // validated — the same "more than one line can share a
            // source" oversell guard $stockRemaining/$variantStockRemaining
            // already give the product/variant levels
            $sourceStockRemaining = $sourcesByVariant->flatten()->merge($sourcesByProduct->flatten())
                ->mapWithKeys(fn ($s) => [$s->id => (float) $s->stock]);

            $subtotal = 0;
            $limitGross = 0.0;      // feature discount_limit: price total before any discount
            $limitLineManual = 0.0; // ...and the discount a person typed on lines
            $profit = 0;
            $lines = [];

            // Tracks stock left to allocate per product as lines are
            // validated, since a single cart can carry more than one line
            // for the same product (e.g. "1 box" + "3 loose pieces" of the
            // same item) — checking each line against $product->stock alone
            // would let every line pass individually while their combined
            // base-unit total oversells the actual stock.
            $stockRemaining = $products->map(fn ($p) => $p->stock);
            // same idea, one level down — a cart can carry two lines of the
            // same variant too (rare, but the same oversell trap applies)
            $variantStockRemaining = $productVariants->map(fn ($v) => $v->stock);
            if ($pooledStock) { // shoe_quick: the pooled figure read under the pool lock replaces this counter's own (possibly stale) row
                foreach ($pooledStock['variants'] as $vid => $pooled) {
                    if ($variantStockRemaining->has($vid)) {
                        $variantStockRemaining[$vid] = $pooled;
                    }
                }
                foreach ($pooledStock['products'] as $pid => $pooled) {
                    if ($stockRemaining->has($pid)) {
                        $stockRemaining[$pid] = $pooled;
                    }
                }
            }

            // computed once, up front — needed here (not just later at
            // deduction time) so an expired-batch shortfall rejects the
            // whole sale before anything is written, the same way a plain
            // stock shortfall does
            $batchTrackingOn = $shop->hasFeature('batch_tracking');
            $sellableRemaining = $batchTrackingOn
                ? $products->map(fn ($p) => \App\Support\BatchStock::sellableQty($p))
                : collect();

            // BOGO/combo promotions (buy N of A, get M of B free/discounted)
            // auto-apply here — computed once against the raw item list
            // before the per-line loop below folds it into each matching
            // line's own discount, same as a manually-typed one would be.
            // Gated the same way batch/serial tracking are — a shop whose
            // 'promotions' feature was later revoked stops having its
            // leftover promotion rows take effect, without needing to
            // delete them.
            $bogoResult = $shop->hasFeature('promotions')
                ? PromotionEngine::computeAutoLineDiscounts($data['items'], $shopId)
                : ['discounts' => [], 'triggeredIds' => []];
            $autoDiscounts = $bogoResult['discounts'];

            foreach ($data['items'] as $index => $item) {
                $product = $products->get($item['product_id']);

                if (! $product) {
                    abort(422, 'পণ্যটি খুঁজে পাওয়া যায়নি — হয়তো এই মুহূর্তে মুছে ফেলা হয়েছে। তালিকা রিলোড করে আবার চেষ্টা করুন।');
                }

                // rent_only products (see Product::canBeSold() — Rental
                // Management, 2026-11-15) exist only to be rented, never
                // sold through the regular POS checkout.
                if (! $product->canBeSold()) {
                    abort(422, "{$product->name} শুধুমাত্র ভাড়ার জন্য — POS থেকে বিক্রি করা যাবে না।");
                }

                // MOQ is a hard gate, not a soft fallback (see docs/
                // FIX_PLAN.md's Phase 30 design note, Part A) — a wholesale
                // line below its own product's minimum is rejected outright,
                // never silently sold at retail. A product with no MOQ set
                // (the overwhelming majority, including every shop that
                // never turned wholesale_tiers on) has none enforced, same
                // as today.
                if ($isWholesale && $product->wholesale_moq !== null && (float) $item['qty'] < $product->wholesale_moq) {
                    abort(422, "{$product->name}-এর পাইকারি সর্বনিম্ন পরিমাণ {$product->wholesale_moq}, আপনি দিয়েছেন {$item['qty']}।");
                }

                $factor = 1;
                // Real bug, found while building dead-stock clearance (see
                // docs/FIX_PLAN.md): discount_price has existed for a while
                // (settable in Stock/Index.vue, shown on barcode labels and
                // exports) but was never actually read here — a cashier
                // always charged the full `price` regardless, silently
                // ignoring whatever markdown the owner had set. Confirmed
                // with Khaled this was never intentional. Only applies to a
                // retail base-product line (never wholesale, which already
                // has its own, usually-lower price; never a pack-unit or
                // variant line, each priced independently below) — and only
                // when actually set, so a shop that's never touched this
                // field sees zero behavior change.
                // Tier takes priority over the flat wholesale_price when
                // both exist — a product with no tier defined (or whose
                // qty doesn't clear any tier's min_qty) falls straight
                // through to the exact same flat-price logic as before, so
                // a shop using only the simple flat price sees zero change.
                $tierPrice = ($tiersOn && $isWholesale) ? $product->wholesaleTierPriceForQty((float) $item['qty']) : null;
                $unitPrice = match (true) {
                    $tierPrice !== null => $tierPrice,
                    $isWholesale && $product->wholesale_price !== null => (float) $product->wholesale_price,
                    default => (float) ($product->discount_price ?? $product->price),
                };
                if (isset($quotedNetUnitByProduct[$product->id])) {
                    $unitPrice = min($unitPrice, $quotedNetUnitByProduct[$product->id]);
                }
                $unitCost = $product->cost;
                $unitLabel = null;
                $variant = null;
                $variantLabel = null;

                if (! empty($item['product_unit_id']) && ! empty($item['product_variant_id'])) {
                    abort(422, "একই লাইনে প্যাক সাইজ ও ভ্যারিয়েন্ট দুটোই বাছাই করা যাবে না।");
                }

                // Fractional qty only makes sense on a weighed product's own
                // base-unit line — a pack size (factor is a whole multiple)
                // or a variant (always whole units) never allows it, and
                // neither does a plain (non-weighed) product line.
                $isWeighedBaseLine = $product->sold_by_weight && empty($item['product_unit_id']) && empty($item['product_variant_id']);
                if (! $isWeighedBaseLine && floor($item['qty']) != $item['qty']) {
                    abort(422, "{$product->name}-এর পরিমাণ পূর্ণ সংখ্যা হতে হবে।");
                }

                // A product with variants must never be sold "in general" —
                // products.stock only means anything as the sum of its
                // variants, so a sale that doesn't name which variant it
                // came from would decrement the total without ever
                // decrementing a specific variant, breaking that invariant.
                if ($product->variants_count > 0 && empty($item['product_variant_id'])) {
                    abort(422, "{$product->name}-এর জন্য একটা সাইজ/রং বাছাই করুন।");
                }

                if (! empty($item['product_unit_id'])) {
                    $pu = $productUnits->get($item['product_unit_id']);
                    if (! $pu || $pu->product_id !== $product->id) {
                        abort(422, "এই এককটি {$product->name}-এর জন্য সঠিক নয়। পেজ রিলোড করে আবার চেষ্টা করুন।");
                    }
                    $factor = $pu->factor;
                    $unitPrice = $pu->price;
                    $unitCost = $product->cost * $factor;
                    $unitLabel = $pu->unit->name;
                } elseif (! empty($item['product_variant_id'])) {
                    $variant = $productVariants->get($item['product_variant_id']);
                    if (! $variant || $variant->product_id !== $product->id) {
                        abort(422, "এই ভ্যারিয়েন্টটি {$product->name}-এর জন্য সঠিক নয়। পেজ রিলোড করে আবার চেষ্টা করুন।");
                    }
                    $unitPrice = $variant->effectivePrice();
                    $unitCost = $variant->effectiveCost();
                    $variantLabel = $variant->label();
                }

                // Part 1 (source_lines): resolve WHICH supplier/brand lot
                // this line actually depletes — a line's own price/cost
                // replaces the variant/product default above wholesale
                // never applies to a lot (variants already ignore it too;
                // see ProductVariant::effectivePrice()), and only the
                // base retail line of a plain product looks at a lot
                // (never a pack-unit conversion, which isn't lot-aware).
                $resolvedSource = null;
                if ($sourcesOn) {
                    $available = $variant
                        ? $sourcesByVariant->get($variant->id, collect())
                        : ((! $isWholesale && empty($item['product_unit_id'])) ? $sourcesByProduct->get($product->id, collect()) : collect());
                    $resolvedSource = self::resolveCheckoutSource($available, $sourceStockRemaining, $item['product_source_id'] ?? null, (float) $item['qty'], $product->name, $variantLabel);
                }
                if ($resolvedSource) {
                    $unitPrice = (float) $resolvedSource->price;
                    $unitCost = (float) $resolvedSource->cost;
                    $sourceStockRemaining[$resolvedSource->id] -= $item['qty'];
                }

                // feature shoe_free_price: the cashier typed a sold amount above the price. It can only RAISE the unit price —
                // selling below it stays what it always was, a line discount.
                if ($freePrice && isset($item['sell_price']) && (float) $item['sell_price'] > (float) $unitPrice) {
                    $unitPrice = round((float) $item['sell_price'], 2);
                }

                $baseQtyNeeded = $item['qty'] * $factor;

                // Baby Park: "stock na thakleo sell korar bebosta" — the
                // owner confirmed this exact line past its stock; skip only
                // the three shortfall ABORTs below, nothing else about this
                // line's pricing/stock-pool math changes, and stock is
                // simply allowed to go negative (see CheckoutRequest's own
                // comment on allow_oversell for why this can be trusted here).
                $oversellAllowed = ! empty($item['allow_oversell']);

                if ($variant) {
                    if (! $oversellAllowed && $variantStockRemaining[$variant->id] < $item['qty']) {
                        abort(422, "পর্যাপ্ত স্টক নেই: {$product->name} ({$variantLabel}) (আছে {$variantStockRemaining[$variant->id]}, লাগবে {$item['qty']})।");
                    }
                    $variantStockRemaining[$variant->id] -= $item['qty'];
                } elseif (! $oversellAllowed && $stockRemaining[$product->id] < $baseQtyNeeded) {
                    abort(422, "পর্যাপ্ত স্টক নেই: {$product->name} (আছে {$stockRemaining[$product->id]}, লাগবে {$baseQtyNeeded})।");
                } elseif (! $oversellAllowed && $batchTrackingOn && $sellableRemaining[$product->id] < $baseQtyNeeded) {
                    // real stock exists, but not enough of it outside an
                    // expired batch — reject outright rather than letting
                    // deduct() silently under-cover the allocation the way
                    // an ordinary untracked-stock shortfall is allowed to
                    abort(422, "{$product->name}-এর পর্যাপ্ত অ-মেয়াদোত্তীর্ণ স্টক নেই — কিছু স্টক এক্সপায়ার্ড ব্যাচে আটকে আছে (বিক্রিযোগ্য আছে {$sellableRemaining[$product->id]}, লাগবে {$baseQtyNeeded})।");
                } else {
                    $stockRemaining[$product->id] -= $baseQtyNeeded;
                    if ($batchTrackingOn) {
                        $sellableRemaining[$product->id] -= $baseQtyNeeded;
                    }
                }

                $rawLineTotal = $unitPrice * $item['qty'];
                // per-line discount is a flat taka amount, never more than
                // the line's own total — never trust the client's arithmetic.
                // Auto-applied BOGO/combo value (if this line is a matching
                // reward line) stacks on top of whatever the cashier typed.
                $lineDiscount = min((float) ($item['discount'] ?? 0) + ($autoDiscounts[$index] ?? 0), $rawLineTotal);
                $lineTotal = $rawLineTotal - $lineDiscount;
                $limitGross += $rawLineTotal;
                $limitLineManual += min((float) ($item['discount'] ?? 0), $rawLineTotal);
                $lineProfit = ($unitPrice - $unitCost) * $item['qty'] - $lineDiscount;

                $subtotal += $lineTotal;
                $profit += $lineProfit;

                $lines[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'source' => $resolvedSource,
                    'qty' => $item['qty'],
                    'price' => $unitPrice,
                    'discount' => $lineDiscount,
                    'cost' => $unitCost,
                    'unit_label' => $unitLabel,
                    'variant_label' => $variantLabel,
                    'unit_factor' => $factor,
                    'base_qty' => $baseQtyNeeded,
                    'imei' => empty($item['imei']) ? null : trim($item['imei']),
                ];
            }

            // resolve / create customer — moved ahead of discount computation
            // because loyalty-point redemption (below) needs to know who's
            // paying before the final discount/total can be settled. An
            // existing customer is locked so a redemption's "does the
            // balance actually cover this" check can't race a concurrent
            // checkout the same way the purchases/supplier-return fixes
            // this session had to guard against.
            $customer = null;
            $phone = trim($data['customer_phone'] ?? '');
            $name = trim($data['customer_name'] ?? '');
            $customerId = $data['customer_id'] ?? null;

            // SEAMAN: a Party picked explicitly (see CheckoutRequest's own
            // comment) — resolved by id, never by phone, since a party is
            // commonly entered with none. Tenant-scoped via Customer's
            // normal global scope, so a cross-shop id simply resolves to
            // nothing (falls through to "no customer attached", same as an
            // unresolvable phone already does) rather than ever attaching
            // the wrong shop's row.
            if ($customerId) {
                $customer = Customer::whereKey($customerId)->lockForUpdate()->first();
            } elseif ($phone !== '') {
                $customer = Customer::where('phone', $phone)->lockForUpdate()->first();
                if (! $customer) {
                    $customer = Customer::create([
                        'shop_id' => $shopId,
                        'name' => $name ?: 'Customer',
                        'phone' => $phone,
                        'due' => 0,
                    ]);
                } elseif ($name !== '' && $customer->name !== $name) {
                    $customer->update(['name' => $name]);
                }
            }

            // Referral reward (see docs/FIX_PLAN.md's "রেফারেল" design
            // note) fires on this customer's FIRST real sale, never a
            // later one — captured here, before this checkout's own Sale
            // row exists, so "did they have any prior sale" can't
            // possibly see this transaction's own row.
            $isCustomersFirstSale = $customer && ! Sale::where('customer_id', $customer->id)->exists();

            // loyalty point redemption — a flat taka discount, same as a
            // coupon, but paid for out of the customer's own point balance
            // instead of the shop's margin
            $redeemPoints = (int) ($data['redeem_points'] ?? 0);
            $loyaltyDiscount = 0.0;
            if ($redeemPoints > 0) {
                if (! $shop->hasFeature('loyalty_points')) {
                    abort(422, 'লয়্যালটি পয়েন্ট ফিচারটি চালু নেই।');
                }
                if (! $customer) {
                    abort(422, 'পয়েন্ট রিডিম করতে কাস্টমারের ফোন নম্বর দিন।');
                }
                if ($redeemPoints > $customer->loyalty_points) {
                    abort(422, "এত পয়েন্ট নেই। বর্তমান পয়েন্ট: {$customer->loyalty_points}।");
                }
                $loyaltyDiscount = round($redeemPoints * (float) $shop->loyalty_point_value, 2);
            }

            // coupon discount stacks on top of the manual overall discount
            // and any point redemption, all clamped together so nothing can
            // push the bill negative
            $couponResult = $shop->hasFeature('promotions')
                ? PromotionEngine::resolveCoupon($data['coupon_code'] ?? null, $subtotal)
                : ['discount' => 0.0, 'promotion' => null];
            // free/staff-meal sale — the whole bill is comped, tracked
            // separately from a manual discount (see Reports::complimentaryReport()).
            // Forcing discount = subtotal here means $total lands on 0 and
            // flows through every check below (tender validation, due-needs-
            // customer, payment_mode) exactly like any other fully-discounted
            // sale already does — no special-casing needed past this point.
            $isComplimentary = (bool) ($data['complimentary'] ?? false);
            $manualDiscount = (float) ($data['discount'] ?? 0);
            $discount = $isComplimentary ? $subtotal : min($manualDiscount + $couponResult['discount'] + $loyaltyDiscount, $subtotal);
            if (! $autoCoverTotal && ! $isComplimentary) {
                self::enforceDiscountLimit($shop, $userId, $limitGross, $limitLineManual + min($manualDiscount, $subtotal));
            }
            $total = $subtotal - $discount;
            $profit -= $discount;

            $vat = 0;
            if ($shop->vat_mode === 'full') {
                // shop-configured rate, backed out of the already VAT-inclusive
                // price — e.g. rate=15 gives total*15/115, same shape for any rate
                $rate = (float) $shop->vat_rate;
                $vat = round($total * $rate / (100 + $rate), 2);
            } elseif ($shop->vat_mode === 'turnover') {
                $vat = round($total * (float) $shop->turnover_rate / 100, 2);
            }

            // unlike VAT above (which is backed out of $total for display —
            // Bangladeshi retail prices are already VAT-inclusive), a
            // restaurant service charge is genuinely additive: it's a
            // percentage added ON TOP of the bill, so it must be folded into
            // $total before payments/due are computed below
            $serviceCharge = 0;
            if ($shop->service_charge_rate !== null) {
                $serviceCharge = round($total * (float) $shop->service_charge_rate / 100, 2);
                $total += $serviceCharge;
            }

            // points earned on what was actually paid (post every
            // discount, including any just-redeemed points) — never on the
            // pre-discount subtotal, or redeeming-then-immediately-earning
            // on the same taka would let points regenerate themselves
            $pointsEarned = 0;
            if ($customer && $shop->hasFeature('loyalty_points') && (float) $shop->loyalty_earn_rate > 0) {
                $pointsEarned = (int) floor($total / 100 * (float) $shop->loyalty_earn_rate);
            }

            if ($autoCoverTotal) {
                // price-preview mode — see the autoCoverTotal docblock above;
                // no real tender exists yet, so this synthesizes one that
                // exactly covers $total and skips every guard that only
                // makes sense once real money/tenders are involved
                $payments = collect([['method' => 'gateway', 'amount' => round($total, 2)]]);
                $tendered = round($total, 2);
                $dueRemainder = 0.0;
                $paymentMode = 'gateway';
            } else {
                // Multi-tender: sum whatever cash/bkash/nagad was actually
                // received; whatever's left of $total becomes the attached
                // customer's due. Never trust a client-computed remainder —
                // it's always $total minus the server-validated tender sum.
                $payments = collect($forcedPayments ?? $data['payments'] ?? [])
                    ->map(fn ($p) => ['method' => $p['method'], 'amount' => round((float) $p['amount'], 2), 'payment_account_id' => $p['payment_account_id'] ?? null])
                    ->values();
                $tendered = round((float) $payments->sum('amount'), 2);

                if ($tendered - $total > 0.01) {
                    abort(422, 'পেমেন্টের পরিমাণ মোট বিলের চেয়ে বেশি হতে পারবে না।');
                }

                $dueRemainder = max(0, round($total - $tendered, 2));

                if ($dueRemainder > 0 && $shop->hasFeature('no_due_sales')) {
                    abort(422, 'এই দোকানে বাকিতে বিক্রি বন্ধ — পুরো টাকা নিয়ে বিল করুন।');
                }

                if ($dueRemainder > 0 && ! $customer) {
                    abort(422, 'বাকি রাখতে হলে কাস্টমারের ফোন নম্বর দিন।');
                }

                // "ক্রেডিট লিমিট" — see docs/FIX_PLAN.md's design note. A
                // null limit (the default, on every shop until the owner
                // sets one) means unlimited, identical to today's behavior
                // — this only ever blocks once a real ceiling is on file.
                if ($dueRemainder > 0 && $customer && $shop->hasFeature('credit_limit')) {
                    $limit = $customer->effectiveCreditLimit();
                    if ($limit !== null && round((float) $customer->due + $dueRemainder, 2) > round($limit, 2) + 0.01) {
                        abort(422, "ক্রেডিট লিমিট ৳".round($limit)." অতিক্রম করবে (বর্তমান বাকি ৳{$customer->due})।");
                    }
                }

                // payment_mode stays a quick-glance single value for backward-
                // compatible display/filtering: the specific method when there's
                // exactly one, 'credit' when it's entirely on due, 'split'
                // whenever more than one tender method is involved or a tender
                // is combined with a due remainder.
                $distinctMethods = $payments->pluck('method')->unique()->count();
                $paymentMode = match (true) {
                    $total <= 0.01 => 'cash', // fully-discounted/free sale — nothing tendered or owed
                    $tendered <= 0.01 => 'credit',
                    $dueRemainder > 0.01 || $distinctMethods > 1 => 'split',
                    default => $payments->first()['method'],
                };
            }

            // invoice number — shared across every branch of one business
            // (invoiceCounterShop() resolves to the main/parent shop, same
            // pattern as articleSettingsShop()), not a per-branch counter.
            // Two sibling branches used to each run their own counter from
            // 1000, so they'd independently reach "INV-1007" at the same
            // time — indistinguishable in the Return/Exchange lookup (a
            // real live report). A shop with no parent is unaffected: its
            // own row IS the counter shop, already locked above.
            $counterShop = $shop->invoiceCounterShop();
            if ($counterShop->id !== $shop->id) {
                $counterShop = Shop::whereKey($counterShop->id)->lockForUpdate()->first();
            }
            // A wholesale sale gets its own 'WS-' series under wholesale_tiers
            // specifically (see docs/FIX_PLAN.md's Phase 30 design note, Part
            // C) — a wholesale sale on a shop that only has the base
            // wholesale_pricing feature (not the fuller wholesale_tiers)
            // keeps the exact INV- series unchanged, same as retail always has.
            if ($isWholesale && $tiersOn) {
                $counterShop->wholesale_invoice_counter += 1;
                $invoiceNo = 'WS-'.$counterShop->wholesale_invoice_counter;
            } else {
                $counterShop->invoice_counter += 1;
                $invoiceNo = 'INV-'.$counterShop->invoice_counter;
            }
            $counterShop->save();

            $sale = Sale::create([
                'shop_id' => $shopId,
                'customer_id' => $customer?->id,
                'user_id' => $userId,
                'invoice_no' => $invoiceNo,
                'date' => ($soldAt ?? now())->toDateString(),
                'time' => ($soldAt ?? now())->toTimeString(),
                'subtotal' => $subtotal,
                'discount' => $discount,
                'is_complimentary' => $isComplimentary,
                'service_charge' => $serviceCharge,
                'vat' => $vat,
                'total' => $total,
                'profit' => $profit,
                'payment_mode' => $paymentMode,
                'sale_type' => $isWholesale ? 'wholesale' : 'retail',
                'prescription_note' => $data['prescription_note'] ?? null,
                'coupon_code' => $couponResult['promotion']?->code,
                // Phase 39 — which Promotion rows the used_count increments
                // below actually hit (coupon + BOGO triggers together), so a
                // later void can give those exact counters back. BOGO ids
                // were purely ephemeral before this; coupon_code alone can't
                // identify a since-renamed code's row.
                'promotion_ids' => array_values(array_unique(array_merge(
                    $couponResult['promotion'] ? [$couponResult['promotion']->id] : [],
                    $bogoResult['triggeredIds'] ?? []
                ))) ?: null,
                'points_earned' => $pointsEarned ?: null,
                'points_redeemed' => $redeemPoints ?: null,
                'client_uuid' => $data['client_uuid'] ?? null,
            ]);

            if ($soldAt) { // New Valance only: a late-entered sale leaves its own line in the activity log (who typed it in, for which day)
                \App\Models\ActivityLog::create([
                    'shop_id' => $shopId, 'user_id' => $userId, 'action' => 'sale.late_entry',
                    'subject_type' => Sale::class, 'subject_id' => $sale->id,
                    'description' => "দেরিতে লেখা বিক্রি {$invoiceNo} — তারিখ ".$soldAt->format('Y-m-d H:i'),
                    'meta' => ['sold_at' => $soldAt->toDateTimeString(), 'entered_at' => now()->toDateTimeString()],
                ]);
            }

            if ($quotation) {
                $quotation->update(['status' => 'converted', 'sale_id' => $sale->id]);
            }

            if ($couponResult['promotion']) {
                Promotion::whereKey($couponResult['promotion']->id)->increment('used_count');
            }
            if ($bogoResult['triggeredIds']) {
                Promotion::whereIn('id', $bogoResult['triggeredIds'])->increment('used_count');
            }

            // $batchTrackingOn was already computed above (needed earlier,
            // for the sellableQty pre-check) — not repeated here
            $serialTrackingOn = $shop->hasFeature('serial_tracking');

            foreach ($lines as $line) {
                $batchAllocations = null;
                $serial = null;

                if ($line['variant']) {
                    // products.stock is maintained as the live sum of its
                    // variants' stock — both move by the same amount so
                    // that invariant holds for every other report/alert
                    // that reads products.stock without knowing variants exist.
                    $line['variant']->applyStockDelta(-$line['qty']);
                    $line['product']->applyStockDelta(-$line['qty']);
                } else {
                    $line['product']->applyStockDelta(-$line['base_qty']);

                    // best-effort ingredient consumption for a recipe-linked
                    // product (e.g. a restaurant dish) — see IngredientConsumption
                    \App\Support\IngredientConsumption::apply($line['product'], $line['base_qty']);

                    // FEFO (soonest-expiry-first) — best-effort bookkeeping
                    // only, never blocks or alters the sale itself; see
                    // BatchStock for why it can't fully cover every sale.
                    // The returned allocation is snapshotted onto the
                    // sale_item so a later void can restore stock to the
                    // exact batch it came from. (Variant lines skip this —
                    // batches aren't variant-aware. Weighed lines skip it
                    // too — batches are a whole-unit pharmacy concept, a
                    // fractional-kg line has no batch of its own to deduct from.)
                    $batchAllocations = ($batchTrackingOn && ! $line['product']->sold_by_weight)
                        ? \App\Support\BatchStock::deduct($line['product'], (int) $line['base_qty'])
                        : null;

                    // Same best-effort spirit as batches — an IMEI typed at
                    // checkout marks that exact unit sold (for warranty
                    // lookup later); a line with no IMEI, or one that
                    // doesn't match any in-stock unit, still sells normally.
                    // (Also meaningless for a weighed line — no single unit
                    // to name a serial for.)
                    if ($serialTrackingOn && $line['imei'] && ! $line['product']->sold_by_weight) {
                        $serial = \App\Support\SerialStock::sell($line['product'], $line['imei']);
                    }
                }

                // Part 1 (source_lines) — the exact lot this line actually
                // depleted, same amount as the variant/product it belongs
                // to (its stock is a SLICE of the mirror's, see the
                // migration's own note on why the mirror keeps summing)
                if ($line['source']) {
                    $line['source']->applyStockDelta(-$line['qty']);
                }

                SaleItem::create([
                    'shop_id' => $shopId,
                    'sale_id' => $sale->id,
                    'product_id' => $line['product']->id,
                    'product_variant_id' => $line['variant']?->id,
                    'product_source_id' => $line['source']?->id,
                    'product_serial_id' => $serial?->id,
                    'product_name' => $line['product']->name,
                    'unit_label' => $line['unit_label'],
                    'variant_label' => $line['variant_label'],
                    'unit_factor' => $line['unit_factor'],
                    'qty' => $line['qty'],
                    'price' => $line['price'],
                    'discount' => $line['discount'],
                    'cost' => $line['cost'],
                    'batch_allocations' => $batchAllocations,
                ]);
            }

            $accountsOn = $shop->hasFeature('payment_accounts');
            foreach ($payments as $payment) {
                SalePayment::create([
                    'shop_id' => $shopId,
                    'sale_id' => $sale->id,
                    'method' => $payment['method'],
                    'amount' => $payment['amount'],
                    // feature payment_accounts: which of the branch's accounts this money lands in (null for every other shop)
                    'payment_account_id' => $accountsOn ? PaymentAccounts::resolve($shopId, $payment['method'], $payment['payment_account_id'] ?? null) : null,
                ]);

                if ($payment['method'] === 'cash') {
                    $shop->cash_balance += $payment['amount'];
                } else { // bkash / nagad / bank / card
                    $shop->bank_balance += $payment['amount'];
                }
            }

            if ($dueRemainder > 0) {
                $customer->increment('due', $dueRemainder);
            }
            $shop->save();

            // Advance booking (shops with the advance_booking feature only — every other shop skips this whole block): the sale above IS the
            // booking, this only tags it. It needs a customer to call back and a real balance left to collect, otherwise it is just a sale.
            if (! empty($data['booking']) && ! $autoCoverTotal && $shop->hasFeature('advance_booking')) { // $autoCoverTotal = the price preview, which tenders everything and rolls back
                if (! $customer || $dueRemainder <= 0.01) {
                    abort(422, 'অগ্রিম বুকিংয়ে কাস্টমারের ফোন নম্বর লাগবে, আর অগ্রিমের পর কিছু বাকি থাকতে হবে।');
                }
                \App\Models\Booking::create([
                    'shop_id' => $shopId,
                    'sale_id' => $sale->id,
                    'customer_id' => $customer->id,
                    'expected_date' => ! empty($data['booking_date']) ? \Illuminate\Support\Carbon::parse($data['booking_date'])->toDateString() : null,
                    'status' => 'open',
                    'user_id' => $userId,
                ]);
            }

            if ($customer) {
                $customer->increment('total_spent', $total);
                $customer->increment('visits');
                if ($redeemPoints > 0) {
                    $customer->decrement('loyalty_points', $redeemPoints);
                }
                if ($pointsEarned > 0) {
                    $customer->increment('loyalty_points', $pointsEarned);
                }

                // Abuse-prevention: $isCustomersFirstSale was captured
                // before this Sale existed (never true again for this
                // customer after this point), and referral_rewarded_at
                // ensures this specific referral is only ever paid out
                // once — a self-referral is already structurally
                // impossible (CustomerController::store() only lets
                // referred_by_customer_id be set at creation, before this
                // row has an id of its own to match against).
                if ($isCustomersFirstSale && $customer->referred_by_customer_id && ! $customer->referral_rewarded_at
                    && $shop->hasFeature('customer_referrals') && $shop->hasFeature('loyalty_points') && (int) $shop->referral_bonus_points > 0) {
                    $referrer = Customer::whereKey($customer->referred_by_customer_id)->lockForUpdate()->first();
                    if ($referrer) {
                        $referrer->increment('loyalty_points', (int) $shop->referral_bonus_points);
                        Activity::log('customer.referralReward', "{$referrer->name} {$customer->name}-কে রেফার করায় {$shop->referral_bonus_points} পয়েন্ট পুরস্কার পেয়েছেন।", $referrer, [
                            'referred_customer_id' => $customer->id,
                            'points' => $shop->referral_bonus_points,
                        ]);
                    }
                    $customer->update(['referral_rewarded_at' => now()]);
                }
            }

            // 'user' (cashier) added so the just-billed receipt sheet can
            // show it when memo_settings.show_cashier is on — every other
            // field that sheet needs (items/customer/payments) was already
            // loaded here
            return $sale->load('items', 'customer', 'payments', 'user');
            // attempts=3: two branches of a shared-stock-pool chain selling
            // the SAME pooled product at the same instant can deadlock (each
            // checkout holds its own shop's product row, then races to lock
            // the whole pool inside applyStockDelta). InnoDB kills one as
            // the deadlock victim; Laravel then re-runs this entire closure
            // from scratch — the fresh attempt re-reads the now-committed
            // stock under lock and either completes normally or 422s
            // "পর্যাপ্ত স্টক নেই", instead of surfacing a raw DB error to
            // the cashier. Safe to retry: everything in here is rolled back
            // together, and the client_uuid idempotency check re-runs first.
        }, 3);
    }

    /**
     * feature discount_limit — the owner decides how much of a bill each staff
     * login may discount. Only what a person typed counts (line discounts and
     * the overall discount); automatic offers, coupons and loyalty points are
     * the shop's own rules, not the salesman's choice. Owner and the
     * login-less gateway are never limited, and a shop without the switch is
     * not touched at all.
     */
    private static function enforceDiscountLimit(Shop $shop, ?int $userId, float $gross, float $typedDiscount): void
    {
        if (! $userId || $gross <= 0 || $typedDiscount <= 0.009 || ! $shop->hasFeature('discount_limit')) {
            return;
        }
        $user = \App\Models\User::withoutGlobalScopes()->find($userId);
        if (! $user || $user->role === 'owner') {
            return;
        }
        $limit = (float) ($user->max_discount_percent ?? 0);
        $percent = $typedDiscount / $gross * 100;
        if ($percent > $limit + 0.005) {
            $allowed = number_format($limit, $limit == floor($limit) ? 0 : 2);
            $given = number_format($percent, 1);
            abort(422, $limit <= 0
                ? 'আপনাকে ছাড় দেওয়ার অনুমতি দেওয়া হয়নি। ছাড় লাগলে মালিককে বলুন।'
                : "আপনার সর্বোচ্চ ছাড়ের সীমা {$allowed}% — এই বিলে {$given}% ছাড় দেওয়া হয়েছে। কমান, অথবা মালিককে বলুন।");
        }
    }

    /**
     * New Valance (shoe_quick) — the date/time a LATE-ENTERED sale is booked on ("a sale made at the counter that was never entered"). Only read for a shop
     * with the switch; for every other shop performCheckout never calls this and a stray sold_at in the payload is simply never looked at.
     * Never in the future; an owner may go back any distance, anyone else at most 35 days. The drawer money is booked now (it is in the till today).
     */
    private static function shoeSoldAt(array $data, ?int $userId): ?\Illuminate\Support\Carbon
    {
        if (empty($data['sold_at'])) {
            return null;
        }
        try {
            $at = \Illuminate\Support\Carbon::parse($data['sold_at']);
        } catch (\Throwable $e) {
            abort(422, 'বিক্রির তারিখ/সময় ঠিক নেই।');
        }
        abort_if($at->isFuture(), 422, 'ভবিষ্যতের তারিখে বিক্রি লেখা যায় না।');
        $isOwner = $userId && \App\Models\User::withoutGlobalScopes()->whereKey($userId)->value('role') === 'owner';
        abort_if(! $isOwner && $at->lt(now()->subDays(35)->startOfDay()), 422, '৩৫ দিনের পুরনো বিক্রি শুধু মালিক লিখতে পারেন।');

        return $at;
    }

    /**
     * New Valance (shoe_quick) — lock every member of each cart variant's / plain product's stock pool (all counters' rows of the same article, id order)
     * and return the pooled figure read UNDER that lock. Done before this counter's own rows are locked, in the same global order applyStockDelta uses,
     * so two counters cannot deadlock each other and the second one sees the first one's sale. [] for a variant/product with no pool (single member).
     *
     * @return array{products: array<int,float>, variants: array<int,float>}
     */
    private static function shoeLockPooledStock(\Illuminate\Support\Collection $productIds, \Illuminate\Support\Collection $variantIds): array
    {
        $out = ['products' => [], 'variants' => []];
        foreach ([[Product::class, $productIds, 'products'], [ProductVariant::class, $variantIds, 'variants']] as [$model, $ids, $key]) {
            if ($ids->isEmpty()) {
                continue;
            }
            $rows = $model::whereIn('id', $ids)->get();
            $members = $rows->flatMap(fn ($r) => $r->stockPoolMemberIds())->unique()->sort()->values();
            if ($members->count() <= $rows->count()) {
                continue; // nothing pooled
            }
            $locked = $model::withoutGlobalScopes()->whereIn('id', $members)->orderBy('id')->lockForUpdate()->get(['id', 'stock'])->keyBy('id');
            foreach ($rows as $r) {
                $memberIds = $r->stockPoolMemberIds();
                if ($memberIds->count() > 1) {
                    $out[$key][$r->id] = (float) $locked->get($memberIds->sort()->first())->stock; // applyStockDelta reads the lowest id's row
                }
            }
        }

        return $out;
    }

    public function barcode(string $barcode)
    {
        // See App\Support\BarcodeResolver's own docblock — the single
        // shared tier1/tier2/tier3 + ZL/ZV/ZC + cross-branch resolver every
        // scan consumer (this endpoint, ReturnController::barcodeLookup())
        // now calls, so they can never drift apart again.
        $result = \App\Support\BarcodeResolver::resolve($barcode);

        return response()->json($result, $result['found'] ? 200 : 404);
    }
}
