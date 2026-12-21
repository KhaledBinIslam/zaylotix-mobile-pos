<?php

use App\Http\Controllers\App\Auth\LoginController;
use App\Http\Controllers\App\Auth\SignupController;
use App\Http\Controllers\App\AccountsController;
use App\Http\Controllers\App\ActivityLogController;
use App\Http\Controllers\App\AdSpendController;
use App\Http\Controllers\App\ArticleController;
use App\Http\Controllers\App\BarcodeLabelController;
use App\Http\Controllers\App\BranchController;
use App\Http\Controllers\App\BrandController;
use App\Http\Controllers\App\CategoryController;
use App\Http\Controllers\App\CourierController;
use App\Http\Controllers\App\CsrfTokenController;
use App\Http\Controllers\App\CustomerController;
use App\Http\Controllers\App\CustomerListController;
use App\Http\Controllers\App\DamageController;
use App\Http\Controllers\App\DeadStockController;
use App\Http\Controllers\App\PriceUpdateController;
use App\Http\Controllers\App\ExpenseController;
use App\Http\Controllers\App\ExportController;
use App\Http\Controllers\App\GatewayCheckoutController;
use App\Http\Controllers\App\GatewayWebhookController;
use App\Http\Controllers\App\AttendanceController;
use App\Http\Controllers\App\CampaignController;
use App\Http\Controllers\App\CashTransactionController;
use App\Http\Controllers\App\PaymentAccountController;
use App\Http\Controllers\App\EmployeeController;
use App\Http\Controllers\App\HeldCartController;
use App\Http\Controllers\App\HelpController;
use App\Http\Controllers\App\CompanyDashboardController;
use App\Http\Controllers\App\HomeController;
use App\Http\Controllers\App\StockMovementController;
use App\Http\Controllers\App\LandingController;
use App\Http\Controllers\App\LoanController;
use App\Http\Controllers\App\LoanPaymentController;
use App\Http\Controllers\App\MedicineCatalogController;
use App\Http\Controllers\App\CdsController;
use App\Http\Controllers\App\EstimatorController;
use App\Http\Controllers\App\IngredientController;
use App\Http\Controllers\App\IngredientWasteController;
use App\Http\Controllers\App\KdsController;
use App\Http\Controllers\App\PreparationController;
use App\Http\Controllers\App\ReservationController;
use App\Http\Controllers\App\WorkPeriodController;
use App\Http\Controllers\RatingController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\App\CatalogSettingController;
use App\Http\Controllers\App\MoreController;
use App\Http\Controllers\App\NotificationController;
use App\Http\Controllers\App\OnboardingController;
use App\Http\Controllers\App\PartyController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\PaymentGatewayController;
use App\Http\Controllers\App\InstallmentController;
use App\Http\Controllers\App\BookingController;
use App\Http\Controllers\App\JewelleryController;
use App\Http\Controllers\App\RentalController;
use App\Http\Controllers\App\SeasonController;
use App\Http\Controllers\App\ServiceTicketController;
use App\Http\Controllers\App\ShopBackupController;
use App\Http\Controllers\App\StockHistoryController;
use App\Http\Controllers\App\StockTransferController;
use App\Http\Controllers\App\SubscriptionRenewalController;
use App\Http\Controllers\App\WhatsappBulkController;
use App\Http\Controllers\App\WhatsappCredentialController;
use App\Http\Controllers\App\WhatsappTemplateController;
use App\Http\Controllers\App\PartnerController;
use App\Http\Controllers\App\PartnerTransactionController;
use App\Http\Controllers\App\PosController;
use App\Http\Controllers\App\SalaryAdvanceController;
use App\Http\Controllers\App\SalaryPaymentController;
use App\Http\Controllers\App\ProductController;
use App\Http\Controllers\App\ProductImportController;
use App\Http\Controllers\App\ProductUnitController;
use App\Http\Controllers\App\ProductVariantController;
use App\Http\Controllers\App\UnitController;
use App\Http\Controllers\App\PromotionController;
use App\Http\Controllers\App\PurchaseController;
use App\Http\Controllers\App\OnlineOrderController;
use App\Http\Controllers\App\OnlineProfitController;
use App\Http\Controllers\App\PurchaseOrderController;
use App\Http\Controllers\App\SalesChannelController;
use App\Http\Controllers\App\QuotationController;
use App\Http\Controllers\App\SerialLookupController;
use App\Http\Controllers\App\ReportController;
use App\Http\Controllers\App\RestaurantTableController;
use App\Http\Controllers\App\ReturnController;
use App\Http\Controllers\App\SalesController;
use App\Http\Controllers\App\SettingController;
use App\Http\Controllers\App\StaffController;
use App\Http\Controllers\App\StockCountController;
use App\Http\Controllers\App\SupplierController;
use App\Http\Controllers\App\SupplierPaymentController;
use App\Http\Controllers\App\SupplierReturnController;
use App\Http\Controllers\App\TableOrderController;
use App\Http\Controllers\App\ClientErrorLogController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/**
 * An already-authenticated visitor still skips straight past the landing
 * page to their own home — this app has no route named `home` or
 * `dashboard` (the shop one is `app.home`, admin's is `admin.dashboard`),
 * so Laravel's `guest` middleware falls back to redirecting an
 * already-authenticated visitor back to `/` when they land on /login,
 * which would otherwise bounce them straight back to /login forever
 * (ERR_TOO_MANY_REDIRECTS) — sending them to their own home directly
 * breaks that loop instead of feeding it.
 *
 * A guest, who previously got redirect()->route('login') here (the login
 * form — with a prefilled demo login and a hardcoded owner/contact footer
 * — as the very first thing anyone saw), now gets the public intro/landing
 * page instead. See LandingController.
 */
// A controller action, not a closure: one closure route makes
// `route:cache` refuse the entire file, and without that cache Laravel
// rebuilds the whole route table on every single request.
Route::get('/', [LandingController::class, 'root']);
Route::get('/ios', [LandingController::class, 'ios'])->name('landing.ios');

// SEAMAN Phase 5 — the read-only party-statement PDF behind a signed,
// expiring URL (the WhatsApp fallback share). NO auth on purpose: the
// recipient is the party, not a user; the signature is the whole gate,
// throttled so the URL can't be brute-forced from outside.
Route::get('/p/statement', [App\Http\Controllers\App\PartyController::class, 'publicStatement'])
    ->middleware(['signed', 'throttle:30,1'])->name('party.publicStatement');

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');
    Route::get('signup', [SignupController::class, 'create'])->name('signup');
    // security-audit fix: signup had no rate limiting at all (unlike
    // login's own 5-attempt/IP+account RateLimiter) — unlimited shop/
    // account creation attempts were possible from a single IP
    Route::post('signup', [SignupController::class, 'store'])->middleware('throttle:signup')->name('signup.store');
});

// Public — no auth. A customer scanning the QR code printed on their paper
// receipt has no Zaylotix account, so this must be reachable without login.
//
// Security-audit fix: {sale} is a plain sequential id — without `signed`,
// anyone could enumerate every sale on the platform (another shop's totals/
// invoice numbers) and post a rating for a sale they never made. The link
// is only ever handed out already-signed (see Sale::ratingUrl(), used by
// the QR code and Public/Rate.vue's own form submit), so a real customer's
// flow is completely unaffected — only a guessed/hand-typed {sale} id with
// no matching signature gets rejected. `throttle` is a second layer against
// a leaked/reused link being hammered.
Route::middleware(['signed', 'throttle:20,1'])->group(function () {
    Route::get('rate/{sale}', [RatingController::class, 'show'])->name('rate.show');
    Route::post('rate/{sale}', [RatingController::class, 'store'])->name('rate.store');
});

// Public — no auth, no signature (meant to be shared freely on WhatsApp/
// Facebook, unlike the rate link above). {slug} is a random token, not a
// sequential id, so there's nothing to enumerate — see CatalogController.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('catalog/{slug}', [CatalogController::class, 'show'])->name('catalog.show');
    // restaurant customers: scan the table QR, see the menu, send the order to the kitchen
    Route::get('menu/{slug}', [\App\Http\Controllers\PublicMenuController::class, 'show'])->name('menu.show');
    Route::post('menu/{slug}/order', [\App\Http\Controllers\PublicMenuController::class, 'order'])->middleware('throttle:qr-order')->name('menu.order');
});

Route::middleware(['shop', 'subscription'])->prefix('app')->name('app.')->group(function () {
    Route::post('logout', [LoginController::class, 'destroy'])->name('logout');

    // always reachable regardless of permission grants
    Route::get('home', [HomeController::class, 'index'])->name('home');
    Route::get('company-dashboard', [CompanyDashboardController::class, 'index'])->name('companyDashboard');
    Route::get('stock-movements', [StockMovementController::class, 'index'])->name('stockMovements');
    Route::get('more', [MoreController::class, 'index'])->name('more');
    Route::get('help', [HelpController::class, 'index'])->name('help');
    Route::get('onboarding', [OnboardingController::class, 'index'])->name('onboarding');
    Route::post('onboarding/complete', [OnboardingController::class, 'complete'])->name('onboarding.complete');
    Route::patch('settings/lang', [SettingController::class, 'updateLang'])->name('settings.lang');
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');
    Route::post('branches/{branch}/switch', [BranchController::class, 'switch'])->name('branches.switch');
    Route::post('branches/sync-catalog', [BranchController::class, 'syncCatalog'])->name('branches.syncCatalog');
    Route::get('stock-transfers', [StockTransferController::class, 'index'])->name('stockTransfers.index');
    Route::post('stock-transfers', [StockTransferController::class, 'store'])->name('stockTransfers.store');
    Route::post('stock-transfers/{transfer}/accept', [StockTransferController::class, 'accept'])->name('stockTransfers.accept');
    Route::post('stock-transfers/{transfer}/reject', [StockTransferController::class, 'reject'])->name('stockTransfers.reject');
    Route::post('client-error-log', [ClientErrorLogController::class, 'store'])->name('clientErrorLog.store')->middleware('throttle:30,1');
    // see docs/SESSION_FIX.md — lets fetchWithSessionRetry.js recover a
    // stale CSRF meta tag on a long-open tab instead of failing with 419
    Route::get('csrf-token', [CsrfTokenController::class, 'show'])->name('csrfToken');
    // Phase 40 (docs/CUSTOMIZATION_AUDIT.md কারণ ৩) — the deployed build's
    // version, for AppLayout's "নতুন সংস্করণ এসেছে — রিফ্রেশ করুন" banner.
    // A tab/PWA that just sits open never navigates, so Inertia's own 409
    // version check never fires for it — this is the lightweight poll that
    // closes that gap (never a forced reload; see sw.js v4 incident).
    Route::get('app-version', fn () => response()->json(['v' => \Inertia\Inertia::getVersion()]))->name('appVersion');

    Route::middleware('perm:pos')->group(function () {
        Route::get('pos', [PosController::class, 'index'])->name('pos');
        Route::post('pos/checkout', [PosController::class, 'checkout'])->middleware('throttle:checkout')->name('pos.checkout');
        Route::post('pos/billing-preview', [PosController::class, 'billingPreview'])->name('pos.billingPreview');
        Route::post('pos/bogo-suggestions', [PosController::class, 'bogoSuggestions'])->name('pos.bogoSuggestions');
        Route::post('pos/discard-offline', [PosController::class, 'discardOffline'])->name('pos.discardOffline');
        Route::get('pos/barcode/{barcode}', [PosController::class, 'barcode'])
            ->middleware('sales.mode')->name('pos.barcode');
        // Scale guard for a shop over PosController::FULL_CATALOG_LIMIT —
        // see index()'s own docblock. Unreachable/unused by every other shop.
        Route::get('pos/search', [PosController::class, 'search'])->name('pos.search');
        Route::get('pos/catalog-sync', [PosController::class, 'catalogSyncChunk'])->name('pos.catalogSync');
        Route::get('products/search', [ProductController::class, 'search'])->name('products.search');
        Route::get('customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
        Route::get('customers/search', [CustomerController::class, 'search'])->name('customers.search');

        Route::post('pos/gateway/{provider}/initiate', [GatewayCheckoutController::class, 'initiate'])->middleware('throttle:checkout')->name('gatewayCheckout.initiate');
        Route::get('pos/gateway/status/{reference}', [GatewayCheckoutController::class, 'status'])->name('gatewayCheckout.status');

        Route::post('work-period/open', [WorkPeriodController::class, 'open'])->name('workPeriod.open');
        Route::post('work-period/{workPeriod}/close', [WorkPeriodController::class, 'close'])->name('workPeriod.close');
        Route::get('work-period/history', [WorkPeriodController::class, 'index'])->name('workPeriod.index');
        Route::get('stock-history', [StockHistoryController::class, 'index'])->name('stockHistory.index');

        Route::post('pos/held-carts', [HeldCartController::class, 'store'])->name('heldCarts.store');
        Route::post('pos/held-carts/{heldCart}/resume', [HeldCartController::class, 'resume'])->name('heldCarts.resume');
        Route::delete('pos/held-carts/{heldCart}', [HeldCartController::class, 'destroy'])->name('heldCarts.destroy');

        Route::middleware('feature:quotations')->group(function () {
            Route::get('quotations', [QuotationController::class, 'index'])->name('quotations.index');
            Route::get('quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
            Route::post('quotations', [QuotationController::class, 'store'])->name('quotations.store');
            Route::put('quotations/{quotation}', [QuotationController::class, 'update'])->name('quotations.update');
            Route::post('quotations/{quotation}/cancel', [QuotationController::class, 'cancel'])->name('quotations.cancel');
        });

        Route::middleware('feature:restaurant_tables')->group(function () {
            Route::get('cds', [CdsController::class, 'index'])->name('cds.index');
            Route::get('restaurant/qr', [\App\Http\Controllers\App\RestaurantQrController::class, 'index'])->name('restaurant.qr');
            // menu management: the dishes as food cards with prep time, station, sizes, add-ons and availability
            Route::middleware('perm:stock')->group(function () {
                Route::get('restaurant/menu', [\App\Http\Controllers\App\MenuManagementController::class, 'index'])->name('restaurant.menu.index');
                Route::post('restaurant/menu', [\App\Http\Controllers\App\MenuManagementController::class, 'store'])->name('restaurant.menu.store');
                Route::post('restaurant/menu/{product}', [\App\Http\Controllers\App\MenuManagementController::class, 'update'])->name('restaurant.menu.update');
                Route::post('restaurant/menu/{product}/availability', [\App\Http\Controllers\App\MenuManagementController::class, 'availability'])->name('restaurant.menu.availability');
            });
            Route::get('kds', [KdsController::class, 'index'])->name('kds.index');
            Route::post('kds/items/{tableOrderItem}/accept', [KdsController::class, 'accept'])->name('kds.accept');
            Route::post('kds/items/{tableOrderItem}/preparing', [KdsController::class, 'preparing'])->name('kds.preparing');
            Route::post('kds/items/{tableOrderItem}/cook', [KdsController::class, 'cook'])->name('kds.cook');
            Route::post('kds/orders/{tableOrder}/step/{step}', [KdsController::class, 'stepAll'])->name('kds.step');
            Route::post('kds/orders/{tableOrder}/cook-all', [KdsController::class, 'cookAll'])->name('kds.cookAll');

            Route::get('reservations', [ReservationController::class, 'index'])->name('reservations.index');
            Route::post('reservations', [ReservationController::class, 'store'])->name('reservations.store');
            Route::put('reservations/{reservation}', [ReservationController::class, 'update'])->name('reservations.update');
            Route::post('reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->name('reservations.cancel');
            Route::post('reservations/{reservation}/no-show', [ReservationController::class, 'noShow'])->name('reservations.noShow');
            Route::post('reservations/{reservation}/seat', [ReservationController::class, 'seat'])->name('reservations.seat');

            Route::get('restaurant/tables', [RestaurantTableController::class, 'index'])->name('restaurant.tables.index');
            Route::post('restaurant/tables', [RestaurantTableController::class, 'store'])->name('restaurant.tables.store');
            Route::delete('restaurant/tables/{restaurantTable}', [RestaurantTableController::class, 'destroy'])->name('restaurant.tables.destroy');
            Route::post('restaurant/tables/{restaurantTable}/open', [RestaurantTableController::class, 'open'])->name('restaurant.tables.open');
            Route::post('restaurant/takeaway', [RestaurantTableController::class, 'openTakeaway'])->name('restaurant.takeaway.open');
            Route::post('restaurant/new-order', [RestaurantTableController::class, 'openOrder'])->name('restaurant.order.open');
            Route::post('restaurant/tables/{restaurantTable}/transfer', [RestaurantTableController::class, 'transfer'])->name('restaurant.tables.transfer');
            Route::post('restaurant/tables/{restaurantTable}/merge', [RestaurantTableController::class, 'merge'])->name('restaurant.tables.merge');

            Route::get('restaurant/orders/{tableOrder}', [TableOrderController::class, 'show'])->name('restaurant.orders.show');
            Route::post('restaurant/orders/{tableOrder}/items', [TableOrderController::class, 'addItem'])->middleware('throttle:checkout')->name('restaurant.orders.items.store');
            Route::delete('restaurant/order-items/{tableOrderItem}', [TableOrderController::class, 'removeItem'])->name('restaurant.orderItems.destroy');
            Route::patch('restaurant/order-items/{tableOrderItem}/decrement', [TableOrderController::class, 'decrementItem'])->name('restaurant.orderItems.decrement');
            Route::patch('restaurant/order-items/{tableOrderItem}/discount', [TableOrderController::class, 'updateItemDiscount'])->name('restaurant.orderItems.discount');
            Route::patch('restaurant/order-items/{tableOrderItem}/note', [TableOrderController::class, 'updateItemNote'])->name('restaurant.orderItems.note');
            Route::post('restaurant/order-items/{tableOrderItem}/toggle-served', [TableOrderController::class, 'toggleServed'])->name('restaurant.orderItems.toggleServed');
            Route::patch('restaurant/orders/{tableOrder}/meta', [TableOrderController::class, 'updateMeta'])->name('restaurant.orders.meta');
            Route::patch('restaurant/orders/{tableOrder}/table', [TableOrderController::class, 'assignTable'])->name('restaurant.orders.assignTable');
            Route::post('restaurant/orders/{tableOrder}/kot', [TableOrderController::class, 'printKot'])->name('restaurant.orders.kot');
            Route::post('restaurant/orders/{tableOrder}/bill', [TableOrderController::class, 'bill'])->middleware('throttle:checkout')->name('restaurant.orders.bill');
            Route::post('restaurant/orders/{tableOrder}/cancel', [TableOrderController::class, 'cancel'])->name('restaurant.orders.cancel');
        });
    });

    Route::middleware('perm:stock')->group(function () {
        Route::get('stock', [ProductController::class, 'index'])->name('stock');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::post('products/{product}/stock-in', [ProductController::class, 'stockIn'])->name('products.stockIn');
        Route::patch('products/{product}/availability', [ProductController::class, 'updateAvailability'])->name('products.availability');

        Route::get('products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
        Route::post('products/import', [ProductImportController::class, 'store'])->name('products.import.store');

        Route::get('medicine-catalog/search', [MedicineCatalogController::class, 'search'])->name('medicineCatalog.search');
        Route::get('products/barcode-lookup/{barcode}', [ProductController::class, 'barcodeLookup'])->name('products.barcodeLookup');

        // Baby Park: sell a one-off item that isn't in the catalog yet,
        // straight from POS — see PosController::quickItem()'s own
        // docblock. Gated here (not under perm:pos) so it's never
        // reachable by a cashier who couldn't already add a product from
        // the Stock page.
        Route::post('pos/quick-item', [PosController::class, 'quickItem'])->name('pos.quickItem');
    });

    // SEAMAN Phase 2 — category → sub-category management; gated so no
    // other shop ever sees the page or can create a child category
    Route::middleware(['perm:stock', 'feature:sub_categories'])->group(function () {
        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::patch('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
    });

    // SEAMAN Phase 4 — brands (per product, overridable per variant)
    Route::middleware(['perm:stock', 'feature:brands'])->group(function () {
        Route::get('brands', [BrandController::class, 'index'])->name('brands.index');
        Route::post('brands', [BrandController::class, 'store'])->name('brands.store');
        Route::patch('brands/{brand}', [BrandController::class, 'update'])->name('brands.update');
        Route::post('brands/{brand}/merge', [BrandController::class, 'merge'])->name('brands.merge');
        Route::delete('brands/{brand}', [BrandController::class, 'destroy'])->name('brands.destroy');
    });

    // SEAMAN Phase 3 — reusable size sets (gated like the rest of the
    // custom-variant work; today only shop #157 carries the feature)
    Route::middleware(['perm:stock', 'feature:variant_options'])->group(function () {
        Route::post('size-sets', [CategoryController::class, 'sizeSetStore'])->name('sizeSets.store');
        Route::patch('size-sets/{sizeSet}', [CategoryController::class, 'sizeSetUpdate'])->name('sizeSets.update');
        Route::delete('size-sets/{sizeSet}', [CategoryController::class, 'sizeSetDestroy'])->name('sizeSets.destroy');
    });

    Route::middleware(['perm:stock', 'feature:dead_stock_clearance'])->group(function () {
        Route::get('dead-stock', [DeadStockController::class, 'index'])->name('deadStock.index');
        Route::patch('dead-stock/days', [DeadStockController::class, 'updateDays'])->name('deadStock.updateDays');
        Route::post('dead-stock/markdown', [DeadStockController::class, 'markdown'])->name('deadStock.markdown');
        Route::post('dead-stock/clear-markdown', [DeadStockController::class, 'clearMarkdown'])->name('deadStock.clearMarkdown');
    });

    Route::middleware('perm:stock')->group(function () {
        Route::get('prices', [PriceUpdateController::class, 'index'])->name('prices.index');
        Route::post('prices/bulk-update', [PriceUpdateController::class, 'bulkUpdate'])->name('prices.bulkUpdate');
    });

    // "ডিজিটাল ক্যাটালগ লিঙ্ক" — see docs/FIX_PLAN.md's design note.
    Route::middleware(['perm:stock', 'feature:digital_catalog'])->group(function () {
        Route::get('catalog', [CatalogSettingController::class, 'index'])->name('catalog.index');
        Route::patch('products/{product}/catalog-visibility', [ProductController::class, 'updateCatalogVisibility'])->name('products.catalogVisibility');
    });

    Route::middleware('perm:stock')->group(function () {
        // standalone unit management — not gated by unit_conversion, since
        // a product's own base unit (pc/kg/etc.) is set regardless of
        // whether pack-size conversion is on
        Route::get('units', [UnitController::class, 'index'])->name('units.index');
        Route::post('units', [UnitController::class, 'store'])->name('units.store');
        Route::put('units/{unit}', [UnitController::class, 'update'])->name('units.update');
        Route::delete('units/{unit}', [UnitController::class, 'destroy'])->name('units.destroy');

        Route::middleware('feature:unit_conversion')->group(function () {
            Route::post('products/{product}/units', [ProductUnitController::class, 'store'])->name('productUnits.store');
            Route::delete('product-units/{productUnit}', [ProductUnitController::class, 'destroy'])->name('productUnits.destroy');
        });

        Route::middleware('feature:product_variants')->group(function () {
            Route::post('products/{product}/variants', [ProductVariantController::class, 'store'])->name('productVariants.store');
            Route::post('products/{product}/variants/bulk', [ProductVariantController::class, 'bulkStore'])->name('productVariants.bulkStore');
            Route::post('products/{product}/variants/color-photo', [ProductVariantController::class, 'updateColorPhoto'])->name('productVariants.updateColorPhoto');
            Route::put('product-variants/{productVariant}', [ProductVariantController::class, 'update'])->name('productVariants.update');
            Route::post('product-variants/{productVariant}/stock-in', [ProductVariantController::class, 'stockIn'])->name('productVariants.stockIn');
            // Baby Park live: "can't remove just 1 piece without deleting
            // the whole variant" — a qty-and-reason correction tool, plus a
            // recount ("set exact") and its own read-only history trail
            Route::post('product-variants/{productVariant}/stock-decrease', [ProductVariantController::class, 'decreaseStock'])->name('productVariants.decreaseStock');
            Route::post('product-variants/{productVariant}/set-exact-stock', [ProductVariantController::class, 'setExactStock'])->name('productVariants.setExactStock');
            Route::post('product-variants/{productVariant}/price', [ProductVariantController::class, 'updatePrice'])->name('productVariants.updatePrice');
            Route::get('product-variants/{productVariant}/history', [ProductVariantController::class, 'history'])->name('productVariants.history');
            Route::delete('product-variants/{productVariant}', [ProductVariantController::class, 'destroy'])->name('productVariants.destroy');
        });

        Route::middleware('feature:serial_tracking')->group(function () {
            Route::get('serials', [SerialLookupController::class, 'index'])->name('serials.index');
        });

        // SEAMAN Phase 6B — "স্টক বসান": the opening-stock grid, and the
        // fill-in-Excel bulk sheet with its dry-run preview
        Route::middleware('feature:opening_stock')->group(function () {
            Route::post('products/{product}/opening-stock', [App\Http\Controllers\App\OpeningStockController::class, 'store'])->name('products.openingStock');
            Route::get('opening-stock/sheet', [App\Http\Controllers\App\OpeningStockController::class, 'sheet'])->name('openingStock.sheet');
            Route::post('opening-stock/upload', [App\Http\Controllers\App\OpeningStockController::class, 'upload'])->name('openingStock.upload');
        });

        // Part 1 — "one product, many sources": a supplier+brand lot's own
        // stock-in, each with its own buying/selling price
        Route::middleware('feature:source_lines')->group(function () {
            Route::post('products/{product}/sources/stock-in', [App\Http\Controllers\App\ProductSourceController::class, 'stockInProduct'])->name('productSources.stockInProduct');
            Route::post('product-variants/{productVariant}/sources/stock-in', [App\Http\Controllers\App\ProductSourceController::class, 'stockInVariant'])->name('productSources.stockInVariant');
            // correction tools — a wrongly-filed lot moved to the right
            // supplier, and pre-fix untracked stock claimed for one
            Route::post('product-sources/{productSource}/move', [App\Http\Controllers\App\ProductSourceController::class, 'move'])->name('productSources.move');
            Route::post('products/{product}/sources/claim', [App\Http\Controllers\App\ProductSourceController::class, 'claimUntrackedProduct'])->name('productSources.claimProduct');
            Route::post('product-variants/{productVariant}/sources/claim', [App\Http\Controllers\App\ProductSourceController::class, 'claimUntrackedVariant'])->name('productSources.claimVariant');
            // SEAMAN: fix a mistyped buy/sell price on one lot, or remove
            // just that one supplier's lot instead of the whole product
            Route::patch('product-sources/{productSource}', [App\Http\Controllers\App\ProductSourceController::class, 'update'])->name('productSources.update');
            Route::delete('product-sources/{productSource}', [App\Http\Controllers\App\ProductSourceController::class, 'destroy'])->name('productSources.destroy');
        });

        // docs/ARTICLE_SERIES_PLAN.md §7 — one-screen new article entry
        Route::middleware('feature:article_series')->group(function () {
            Route::get('articles/create', [ArticleController::class, 'create'])->name('articles.create');
            Route::post('articles', [ArticleController::class, 'store'])->name('articles.store');
            Route::get('articles/peek-serial', [ArticleController::class, 'peekSerial'])->name('articles.peekSerial');
            Route::get('articles/size-group-settings', [ArticleController::class, 'sizeGroupSettingsEdit'])->name('articles.sizeGroupSettings.edit');
            Route::patch('articles/size-group-settings', [ArticleController::class, 'sizeGroupSettingsUpdate'])->name('articles.sizeGroupSettings.update');
            // docs/ARTICLE_SERIES_PLAN.md §9
            Route::get('articles/serial-settings', [ArticleController::class, 'serialSettingsEdit'])->name('articles.serialSettings.edit');
            Route::patch('articles/serial-settings', [ArticleController::class, 'serialSettingsUpdate'])->name('articles.serialSettings.update');
            Route::get('articles/color-code-settings', [ArticleController::class, 'colorCodeSettingsEdit'])->name('articles.colorCodeSettings.edit');
            Route::patch('articles/color-code-settings', [ArticleController::class, 'colorCodeSettingsUpdate'])->name('articles.colorCodeSettings.update');
            Route::get('articles/cost-code-settings', [ArticleController::class, 'costCodeSettingsEdit'])->name('articles.costCodeSettings.edit');
            Route::patch('articles/cost-code-settings', [ArticleController::class, 'costCodeSettingsUpdate'])->name('articles.costCodeSettings.update');
        });
    });

    Route::middleware('perm:sales_history')->group(function () {
        Route::get('sales', [SalesController::class, 'index'])->name('sales');
        Route::get('sales/{sale}', [SalesController::class, 'show'])->name('sales.show');
    });

    // Phase 39: owner always passes perm: (User::hasPermission() is
    // unconditionally true for owners); a cashier only with the explicit
    // sales_void grant — ungranted by default everywhere, so this stays
    // effectively owner-only until an owner deliberately delegates it.
    Route::middleware('perm:sales_void')->group(function () {
        Route::delete('sales/{sale}', [SalesController::class, 'destroy'])->name('sales.destroy');
    });

    Route::middleware(['perm:barcode_labels', 'feature:barcode_printing'])->group(function () {
        Route::get('barcode-labels', [BarcodeLabelController::class, 'index'])->name('barcodeLabels.index');
        Route::post('barcode-labels/printed', [BarcodeLabelController::class, 'recordPrinted'])->name('barcodeLabels.printed');
        // gated by barcode_labels, not stock — printing a label for a
        // variant that happens to be missing one is part of the SAME job
        // this page already does, not a stock-editing action
        Route::patch('product-variants/{productVariant}/barcode/generate', [BarcodeLabelController::class, 'generateVariantBarcode'])
            ->middleware('feature:product_variants')->name('productVariants.generateBarcode');
        Route::patch('products/{product}/barcode/generate', [BarcodeLabelController::class, 'generateProductBarcode'])->name('products.generateBarcode');
    });

    Route::middleware('perm:customers')->group(function () {
        Route::get('customers', [CustomerController::class, 'index'])->name('customers');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');

        // plain customer-browsing tool, deliberately separate from the
        // due-ledger page above — reported live: "customer list" in the
        // menu shouldn't land on a page titled/framed as "due ledger"
        Route::get('customer-list', [CustomerListController::class, 'index'])->name('customerList.index');
        Route::patch('customer-list/{customer}/toggle-marketing', [CustomerListController::class, 'toggleMarketing'])->name('customerList.toggleMarketing');

        Route::middleware('feature:credit_limit')->group(function () {
            Route::patch('customers/{customer}/credit-limit', [CustomerController::class, 'updateCreditLimit'])->name('customers.creditLimit');
        });

        Route::middleware('feature:wholesale_pricing')->group(function () {
            Route::patch('customers/{customer}/wholesale', [CustomerController::class, 'updateWholesale'])->name('customers.wholesale');
        });
    });

    Route::middleware(['perm:export', 'feature:export'])->group(function () {
        Route::get('customer-list/export', [CustomerListController::class, 'exportSelected'])->name('customerList.exportSelected');
    });

    // SEAMAN Phase 5 — corporate parties & dues (a party IS a customer
    // with party_type set; all money math stays in the existing due system)
    Route::middleware(['perm:customers', 'feature:parties'])->group(function () {
        Route::get('parties', [PartyController::class, 'index'])->name('parties.index');
        Route::post('parties', [PartyController::class, 'store'])->name('parties.store');
        Route::get('parties/{customer}', [PartyController::class, 'show'])->name('parties.show');
        Route::patch('parties/{customer}', [PartyController::class, 'update'])->name('parties.update');
        Route::get('parties/{customer}/statement', [PartyController::class, 'statement'])->name('parties.statement');
        Route::get('parties/{customer}/statement-pdf', [PartyController::class, 'statementPdf'])->name('parties.statementPdf');
        Route::get('parties/{customer}/bills/{sale}/pdf', [PartyController::class, 'billPdf'])->name('parties.billPdf');
        Route::post('parties/{customer}/share-link', [PartyController::class, 'shareLink'])->name('parties.shareLink');
    });

    // voiding walks money back out of the drawer — that's a `due` power
    // (same as collecting), not a mere customer-browsing one
    Route::middleware(['perm:due', 'feature:parties'])->group(function () {
        Route::post('payments/{payment}/void', [PaymentController::class, 'void'])->name('payments.void');
    });

    Route::middleware('perm:due')->group(function () {
        Route::post('customers/{customer}/payments', [PaymentController::class, 'store'])->name('payments.store');
        Route::post('customers/{customer}/payments/full', [PaymentController::class, 'full'])->name('payments.full');
        Route::get('customers/{customer}/payments', [PaymentController::class, 'history'])->name('payments.history');
        Route::get('customers/{customer}/invoices', [PaymentController::class, 'invoices'])->name('payments.invoices');
        // Phase 39 — spends a void-created advance_balance against the
        // customer's running due; a pure internal transfer, no cash moves
        Route::post('customers/{customer}/payments/apply-advance', [PaymentController::class, 'applyAdvance'])->name('payments.applyAdvance');
    });

    Route::middleware(['perm:installments', 'feature:installment_sales'])->group(function () {
        Route::get('installments', [InstallmentController::class, 'index'])->name('installments.index');
        Route::post('installments', [InstallmentController::class, 'store'])->name('installments.store');
        Route::get('installments/{plan}', [InstallmentController::class, 'show'])->name('installments.show');
        Route::post('installments/{plan}/cancel', [InstallmentController::class, 'cancel'])->name('installments.cancel');
        Route::post('installments/{plan}/pickup', [InstallmentController::class, 'pickup'])->name('installments.pickup');
        Route::post('installments/{plan}/undo-pickup', [InstallmentController::class, 'undoPickup'])->name('installments.undoPickup');
    });

    // "অগ্রিম বুকিং" — whoever can sell can take / hand over a booking; the money still moves through PaymentController
    // Jewellery shops (feature jewellery): gold/silver by weight, the day's rate, karat converter
    Route::middleware(['perm:pos', 'feature:jewellery'])->group(function () {
        Route::get('jewellery', [JewelleryController::class, 'index'])->name('jewellery.index');
        Route::get('jewellery/calculator', [JewelleryController::class, 'calculator'])->name('jewellery.calculator');
    });
    Route::middleware(['perm:stock', 'feature:jewellery'])->group(function () {
        Route::post('jewellery/rates', [JewelleryController::class, 'saveRates'])->name('jewellery.rates');
        Route::post('jewellery', [JewelleryController::class, 'store'])->name('jewellery.store');
        Route::put('jewellery/{item}', [JewelleryController::class, 'update'])->name('jewellery.update');
    });

    Route::middleware(['perm:pos', 'feature:advance_booking'])->group(function () {
        Route::get('bookings', [BookingController::class, 'index'])->name('bookings.index');
        Route::post('bookings/{booking}/collect', [BookingController::class, 'collect'])->middleware('throttle:checkout')->name('bookings.collect');
        Route::post('bookings/{booking}/deliver-with-due', [BookingController::class, 'deliverWithDue'])->name('bookings.deliverWithDue');
    });

    Route::middleware(['perm:rentals', 'feature:rentals'])->group(function () {
        Route::get('rentals', [RentalController::class, 'index'])->name('rentals.index');
        Route::get('rentals/lookup', [RentalController::class, 'lookup'])->name('rentals.lookup');
        Route::post('rentals', [RentalController::class, 'store'])->middleware('throttle:checkout')->name('rentals.store');
        Route::get('rentals/{rental}', [RentalController::class, 'show'])->name('rentals.show');
        Route::post('rentals/{rental}/return', [RentalController::class, 'processReturn'])->middleware('throttle:checkout')->name('rentals.processReturn');
    });

    Route::middleware('feature:ingredient_tracking')->group(function () {
        Route::get('ingredients', [IngredientController::class, 'index'])->name('ingredients.index');
        Route::post('ingredients', [IngredientController::class, 'store'])->name('ingredients.store');
        Route::put('ingredients/{ingredient}', [IngredientController::class, 'update'])->name('ingredients.update');
        Route::delete('ingredients/{ingredient}', [IngredientController::class, 'destroy'])->name('ingredients.destroy');
        Route::put('products/{product}/recipe', [IngredientController::class, 'saveRecipe'])->name('products.recipe.save');
        // a write-off changes stock AND profit, so it needs the stock permission (the ingredient screen itself has none)
        Route::post('ingredients/{ingredient}/waste', [IngredientWasteController::class, 'store'])->middleware('perm:stock')->name('ingredients.waste.store');

        Route::get('preparations', [PreparationController::class, 'index'])->name('preparations.index');
        Route::post('preparations', [PreparationController::class, 'store'])->name('preparations.store');

        Route::get('estimator', [EstimatorController::class, 'index'])->name('estimator.index');
        Route::post('estimator/calculate', [EstimatorController::class, 'calculate'])->name('estimator.calculate');
    });

    Route::middleware(['perm:purchases', 'feature:purchases'])->group(function () {
        Route::get('purchases', [PurchaseController::class, 'index'])->name('purchases.index');
        Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');
        Route::post('purchases/{purchase}/receive', [PurchaseController::class, 'markReceived'])->name('purchases.receive');
    });

    // "real PO/GRN" — see docs/FIX_PLAN.md's design note
    Route::middleware(['perm:purchases', 'feature:purchase_orders'])->group(function () {
        Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->name('purchaseOrders.index');
        Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->name('purchaseOrders.store');
        Route::get('purchase-orders/{po}', [PurchaseOrderController::class, 'show'])->name('purchaseOrders.show');
        Route::post('purchase-orders/{po}/receive', [PurchaseOrderController::class, 'receive'])->name('purchaseOrders.receive');
        Route::post('purchase-orders/{po}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchaseOrders.cancel');
    });

    // "Online Business" module, part 1 — see docs/FIX_PLAN.md's design note
    Route::middleware(['perm:online_business', 'feature:online_business'])->group(function () {
        Route::get('channels', [SalesChannelController::class, 'index'])->name('channels.index');
        Route::post('channels', [SalesChannelController::class, 'store'])->name('channels.store');
        Route::put('channels/{channel}', [SalesChannelController::class, 'update'])->name('channels.update');
        Route::delete('channels/{channel}', [SalesChannelController::class, 'destroy'])->name('channels.destroy');
        Route::get('channels/{channel}/prices', [SalesChannelController::class, 'prices'])->name('channels.prices');
        Route::patch('channels/{channel}/prices/{product}', [SalesChannelController::class, 'setPrice'])->name('channels.setPrice');

        // online orders — see docs/FIX_PLAN.md's Phase 32 design note
        Route::get('online-orders', [OnlineOrderController::class, 'index'])->name('onlineOrders.index');
        Route::get('online-orders/create', [OnlineOrderController::class, 'create'])->name('onlineOrders.create');
        Route::get('online-orders/customer-risk', [OnlineOrderController::class, 'customerRisk'])->name('onlineOrders.customerRisk');
        // scan-to-add's server fallback (sibling-branch ZV/ZC stickers) — see OnlineOrderController::barcode()
        Route::get('online-orders/barcode/{barcode}', [OnlineOrderController::class, 'barcode'])->name('onlineOrders.barcode');
        Route::post('online-orders/csv-preview', [OnlineOrderController::class, 'csvPreview'])->name('onlineOrders.csvPreview');
        Route::post('online-orders/csv-import', [OnlineOrderController::class, 'csvImport'])->name('onlineOrders.csvImport');
        Route::post('online-orders', [OnlineOrderController::class, 'store'])->name('onlineOrders.store');
        Route::get('online-orders/{onlineOrder}', [OnlineOrderController::class, 'show'])->name('onlineOrders.show');
        Route::patch('online-orders/{onlineOrder}/transition', [OnlineOrderController::class, 'transition'])->name('onlineOrders.transition');
        Route::post('online-orders/{onlineOrder}/deliver', [OnlineOrderController::class, 'deliver'])->name('onlineOrders.deliver');
        Route::post('online-orders/{onlineOrder}/cancel', [OnlineOrderController::class, 'cancel'])->name('onlineOrders.cancel');
        // couriers — see docs/FIX_PLAN.md's Phase 33 design note
        Route::get('couriers', [CourierController::class, 'index'])->name('couriers.index');
        Route::post('couriers', [CourierController::class, 'store'])->name('couriers.store');
        Route::put('couriers/{courier}', [CourierController::class, 'update'])->name('couriers.update');
        Route::delete('couriers/{courier}', [CourierController::class, 'destroy'])->name('couriers.destroy');
        Route::get('couriers/{courier}', [CourierController::class, 'show'])->name('couriers.show');
        Route::post('couriers/{courier}/settle', [CourierController::class, 'settle'])->name('couriers.settle');

        // ad spend + overhead allocation — see docs/FIX_PLAN.md's Phase 35 design note
        Route::get('ads', [AdSpendController::class, 'index'])->name('ads.index');
        Route::post('ads', [AdSpendController::class, 'store'])->name('ads.store');
        Route::put('ads/overhead-rule', [AdSpendController::class, 'updateOverheadRule'])->name('ads.overheadRule');

        // profit engine and reports — see docs/FIX_PLAN.md's Phase 36 design note
        Route::get('online-profit', [OnlineProfitController::class, 'index'])->name('onlineProfit.index');
    });

    Route::middleware(['perm:expenses', 'feature:expenses'])->group(function () {
        Route::get('expenses', [ExpenseController::class, 'index'])->name('expenses');
        Route::post('expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    });

    Route::middleware(['perm:damages', 'feature:damages'])->group(function () {
        Route::post('damages', [DamageController::class, 'store'])->name('damages.store');
    });

    Route::middleware(['perm:returns', 'feature:returns'])->group(function () {
        Route::get('returns', [ReturnController::class, 'index'])->name('returns.index');
        Route::post('returns', [ReturnController::class, 'store'])->name('returns.store');
        Route::get('returns/lookup', [ReturnController::class, 'lookup'])->name('returns.lookup');
        Route::get('returns/barcode/{barcode}', [ReturnController::class, 'barcodeLookup'])->name('returns.barcode');
        Route::post('returns/process', [ReturnController::class, 'process'])->middleware('throttle:checkout')->name('returns.process');
    });

    Route::middleware(['perm:stock_count', 'feature:stock_count'])->group(function () {
        Route::post('stock-count', [StockCountController::class, 'store'])->name('stockCount.store');
    });

    Route::middleware(['perm:service_billing', 'feature:service_billing'])->group(function () {
        Route::get('service-tickets', [ServiceTicketController::class, 'index'])->name('serviceTickets.index');
        Route::post('service-tickets', [ServiceTicketController::class, 'store'])->name('serviceTickets.store');
        Route::get('service-tickets/{ticket}', [ServiceTicketController::class, 'show'])->name('serviceTickets.show');
        Route::post('service-tickets/{ticket}/items', [ServiceTicketController::class, 'addItem'])->name('serviceTickets.items.store');
        Route::delete('service-ticket-items/{item}', [ServiceTicketController::class, 'removeItem'])->name('serviceTickets.items.destroy');
        Route::patch('service-tickets/{ticket}', [ServiceTicketController::class, 'updateStatus'])->name('serviceTickets.update');
        Route::patch('service-tickets/{ticket}/customer', [ServiceTicketController::class, 'updateCustomer'])->name('serviceTickets.updateCustomer');
        Route::post('service-tickets/{ticket}/bill', [ServiceTicketController::class, 'bill'])->name('serviceTickets.bill');
        Route::post('service-tickets/{ticket}/cancel', [ServiceTicketController::class, 'cancel'])->name('serviceTickets.cancel');
    });

    Route::middleware(['perm:accounts', 'feature:accounts'])->group(function () {
        Route::get('accounts', [AccountsController::class, 'index'])->name('accounts');
        Route::get('accounts/stock-value', [AccountsController::class, 'stockValueDetail'])->name('accounts.stockValue');
        Route::get('accounts/profit', [AccountsController::class, 'profit'])->name('accounts.profit');
        Route::get('accounts/stock-value/suppliers', [AccountsController::class, 'stockValueBySupplier'])->name('accounts.stockValueBySupplier');
        Route::get('accounts/ledger', [CashTransactionController::class, 'index'])->name('cashLedger.index');
        Route::post('accounts/ledger', [CashTransactionController::class, 'store'])->name('cashLedger.store');
        Route::get('accounts/loans', [LoanController::class, 'index'])->name('loans.index');
        Route::post('accounts/loans', [LoanController::class, 'store'])->name('loans.store');
        Route::post('accounts/loans/{loan}/payments', [LoanPaymentController::class, 'store'])->name('loans.payments.store');

        Route::middleware(['owner', 'feature:partners'])->group(function () {
            Route::get('accounts/partners', [PartnerController::class, 'index'])->name('partners.index');
            Route::post('accounts/partners', [PartnerController::class, 'store'])->name('partners.store');
            Route::post('accounts/partners/{partner}/transactions', [PartnerTransactionController::class, 'store'])->name('partners.transactions.store');
        });
    });

    // payment accounts per branch — owner only (feature payment_accounts)
    Route::middleware(['owner', 'feature:payment_accounts'])->prefix('payment-accounts')->name('paymentAccounts.')->group(function () {
        Route::get('/', [PaymentAccountController::class, 'index'])->name('index');
        Route::get('/{account}', [PaymentAccountController::class, 'show'])->whereNumber('account')->name('show');
        Route::post('/', [PaymentAccountController::class, 'storeAccount'])->name('store');
        Route::post('/standard', [PaymentAccountController::class, 'seedStandard'])->name('standard');
        Route::post('/transfer', [PaymentAccountController::class, 'transfer'])->name('transfer');
        Route::put('/{account}', [PaymentAccountController::class, 'updateAccount'])->whereNumber('account')->name('update');
        Route::post('/{account}/entry', [PaymentAccountController::class, 'entry'])->whereNumber('account')->name('entry');
    });

    // salary details are owner-only — a cashier never needs to see what
    // colleagues are paid
    Route::middleware(['owner', 'feature:hr_payroll'])->group(function () {
        Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::put('employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');

        Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::post('attendance', [AttendanceController::class, 'mark'])->name('attendance.mark');

        Route::post('employees/{employee}/advances', [SalaryAdvanceController::class, 'store'])->name('employees.advances.store');

        Route::get('payroll', [SalaryPaymentController::class, 'index'])->name('payroll.index');
        Route::post('employees/{employee}/salary', [SalaryPaymentController::class, 'store'])->name('payroll.pay');
    });

    // data tables (sales, purchases, expenses, ingredients, riders …): one screen, access is checked per table inside the controller
    Route::get('tables', [\App\Http\Controllers\App\DataTableController::class, 'index'])->name('tables.index');
    Route::get('tables/{key}', [\App\Http\Controllers\App\DataTableController::class, 'show'])->name('tables.show');

    Route::middleware(['perm:reports', 'feature:reports'])->group(function () {
        Route::get('reports', [ReportController::class, 'index'])->name('reports');
        Route::get('daily-khata', [\App\Http\Controllers\App\DailyKhataController::class, 'index'])->name('dailyKhata');
    });

    Route::middleware(['perm:export', 'feature:export'])->group(function () {
        Route::get('export/{kind}', [ExportController::class, 'download'])->name('export');
        Route::get('export-all', [ExportController::class, 'downloadAll'])->name('export.all');
    });

    Route::middleware('perm:settings')->group(function () {
        Route::post('settings/logo', [SettingController::class, 'updateLogo'])->name('settings.logo');
        Route::patch('settings/receipt-footer', [SettingController::class, 'updateReceiptFooter'])->name('settings.receiptFooter');
        Route::patch('settings/bin', [SettingController::class, 'updateBinNo'])->name('settings.binNo');
        Route::patch('settings/hardware-scanner', [SettingController::class, 'updateHardwareScanner'])->name('settings.hardwareScanner');
        Route::patch('settings/business-info', [SettingController::class, 'updateBusinessInfo'])->name('settings.businessInfo');
        Route::patch('settings/memo', [SettingController::class, 'updateMemoSettings'])->name('settings.memo');
        Route::patch('settings/label', [SettingController::class, 'updateLabelSettings'])->name('settings.label');
        Route::patch('settings/mobile-nav', [SettingController::class, 'updateMobileNav'])->name('settings.mobileNav');
        Route::patch('settings/offline-sync-mode', [SettingController::class, 'updateOfflineSyncMode'])->name('settings.offlineSyncMode');
        Route::patch('settings/sale-notification', [SettingController::class, 'updateSaleNotification'])->name('settings.saleNotification');
        Route::get('receipt-label-settings', [SettingController::class, 'receiptLabelEdit'])->name('settings.receiptLabel');

        Route::middleware('feature:vat')->group(function () {
            Route::patch('settings/vat', [SettingController::class, 'updateVat'])->name('settings.vat');
        });

        Route::middleware('feature:restaurant_tables')->group(function () {
            Route::patch('settings/service-charge', [SettingController::class, 'updateServiceCharge'])->name('settings.serviceCharge');
        });

        Route::middleware('feature:loyalty_points')->group(function () {
            Route::patch('settings/loyalty', [SettingController::class, 'updateLoyalty'])->name('settings.loyalty');
        });

        Route::middleware('feature:credit_limit')->group(function () {
            Route::patch('settings/credit-limit', [SettingController::class, 'updateCreditLimit'])->name('settings.creditLimit');
        });

        Route::middleware('feature:product_variants')->group(function () {
            Route::patch('settings/variant-defaults', [SettingController::class, 'updateVariantDefaults'])->name('settings.variantDefaults');
        });

        Route::middleware('feature:restaurant_tables')->group(function () {
            Route::patch('settings/kitchen-whatsapp', [SettingController::class, 'updateKitchenWhatsapp'])->name('settings.kitchenWhatsapp');
            Route::patch('settings/restaurant-prefs', [SettingController::class, 'updateRestaurantPrefs'])->name('settings.restaurantPrefs');
        });
    });

    // Phase 39 — void age-limit policy: owner-only (not perm:settings),
    // since it directly controls who can reverse money/stock and when
    Route::middleware('owner')->group(function () {
        Route::patch('settings/void-time-limit', [SettingController::class, 'updateVoidTimeLimit'])->name('settings.voidTimeLimit');
    });

    // cashier management — owner-only, regardless of any permission grant,
    // and additionally an admin-controlled feature (a plan tier can decide
    // whether a shop is allowed a cashier at all)
    Route::middleware(['owner', 'feature:cashier_management'])->group(function () {
        Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
        Route::put('staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
        Route::delete('staff/{staff}', [StaffController::class, 'destroy'])->name('staff.destroy');
    });

    // owner's own self-service full-data backup (production-readiness
    // audit) — deliberately owner-only, not perm:export, since it includes
    // every customer's phone/due history. Also an Ultimate-tier admin-
    // granted feature, same as every other premium capability, per
    // Khaled's explicit request — not given to every shop by default.
    Route::middleware(['owner', 'feature:shop_backup'])->group(function () {
        Route::get('shop-backups', [ShopBackupController::class, 'index'])->name('shopBackups.index');
        Route::post('shop-backups', [ShopBackupController::class, 'store'])->name('shopBackups.store');
        Route::get('shop-backups/{shopBackup}/download', [ShopBackupController::class, 'download'])->name('shopBackups.download');
        Route::delete('shop-backups/{shopBackup}', [ShopBackupController::class, 'destroy'])->name('shopBackups.destroy');
    });

    // activity log — owner-only (a cashier reviewing an audit trail of
    // their own actions defeats the point), admin-gated like every other
    // capability
    Route::middleware(['owner', 'feature:activity_log'])->group(function () {
        Route::get('activity', [ActivityLogController::class, 'index'])->name('activity');
    });

    // payment gateway credentials — owner-only regardless of any 'settings'
    // permission delegation; a cashier login must never see or configure a
    // merchant API secret, same reasoning as staff/activity-log above
    Route::middleware('owner')->group(function () {
        Route::get('payment-gateways', [PaymentGatewayController::class, 'index'])->name('paymentGateways.index');
        Route::post('payment-gateways/{provider}', [PaymentGatewayController::class, 'store'])->name('paymentGateways.store');
        Route::patch('payment-gateways/{provider}/toggle', [PaymentGatewayController::class, 'toggle'])->name('paymentGateways.toggle');
        Route::delete('payment-gateways/{provider}', [PaymentGatewayController::class, 'destroy'])->name('paymentGateways.destroy');

        Route::get('subscription-renewal', [SubscriptionRenewalController::class, 'index'])->name('subscriptionRenewal.index');
        Route::post('subscription-renewal/{provider}/initiate', [SubscriptionRenewalController::class, 'initiate'])->name('subscriptionRenewal.initiate');
        Route::get('subscription-renewal/status/{reference}', [SubscriptionRenewalController::class, 'status'])->name('subscriptionRenewal.status');

        // WhatsApp Business (Meta Cloud API) — same "owner-only, bring your
        // own key" shape as payment gateways above; connecting/reading the
        // access token is owner-only regardless of feature grant
        Route::get('whatsapp-business', [WhatsappCredentialController::class, 'index'])->name('whatsappCredential.index');
        Route::post('whatsapp-business', [WhatsappCredentialController::class, 'store'])->name('whatsappCredential.store');
        Route::post('whatsapp-business/test', [WhatsappCredentialController::class, 'test'])->name('whatsappCredential.test');
        Route::patch('whatsapp-business/toggle', [WhatsappCredentialController::class, 'toggle'])->name('whatsappCredential.toggle');
        Route::delete('whatsapp-business', [WhatsappCredentialController::class, 'destroy'])->name('whatsappCredential.destroy');
    });

    // a bill's memo from the shop's own WhatsApp Business number — permission (pos or sales_history) is checked in the controller
    Route::post('sales/{sale}/whatsapp', [\App\Http\Controllers\App\WhatsappInvoiceController::class, 'send'])
        ->middleware('feature:whatsapp_api_invoice')->name('sales.whatsapp');

    Route::middleware(['owner', 'feature:whatsapp_bulk'])->group(function () {
        Route::get('whatsapp-bulk', [WhatsappBulkController::class, 'index'])->name('whatsappBulk.index');
        Route::post('whatsapp-bulk/send', [WhatsappBulkController::class, 'send'])->name('whatsappBulk.send');
        Route::post('whatsapp-bulk/import-contacts', [WhatsappBulkController::class, 'importContacts'])->name('whatsappBulk.importContacts');
        Route::get('whatsapp-bulk/import-template', [WhatsappBulkController::class, 'importTemplate'])->name('whatsappBulk.importTemplate');

        Route::post('whatsapp-templates', [WhatsappTemplateController::class, 'store'])->name('whatsappTemplates.store');
        Route::put('whatsapp-templates/{whatsappMessageTemplate}', [WhatsappTemplateController::class, 'update'])->name('whatsappTemplates.update');
        Route::delete('whatsapp-templates/{whatsappMessageTemplate}', [WhatsappTemplateController::class, 'destroy'])->name('whatsappTemplates.destroy');
    });

    Route::middleware(['perm:promotions', 'feature:promotions'])->group(function () {
        Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index');
        Route::post('promotions', [PromotionController::class, 'store'])->name('promotions.store');
        Route::put('promotions/{promotion}', [PromotionController::class, 'update'])->name('promotions.update');
        Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])->name('promotions.destroy');
    });

    // "সিজন ক্যাম্পেইন কিট" — reuses the promotions permission since a
    // campaign's whole point is bundling an existing promo with a segment
    // + message; see docs/FIX_PLAN.md's design note.
    Route::middleware(['perm:promotions', 'feature:season_campaigns'])->group(function () {
        Route::get('campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::post('campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
        Route::put('campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
        Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])->name('campaigns.destroy');
        Route::post('campaigns/{campaign}/launch', [CampaignController::class, 'launch'])->name('campaigns.launch');

        Route::post('seasons', [SeasonController::class, 'store'])->name('seasons.store');
        Route::put('seasons/{season}', [SeasonController::class, 'update'])->name('seasons.update');
        Route::delete('seasons/{season}', [SeasonController::class, 'destroy'])->name('seasons.destroy');
        Route::get('seasons/{season}/stock-plan', [SeasonController::class, 'stockPlan'])->name('seasons.stockPlan');
    });

    // "সিজন স্টক প্ল্যানার"-এর draft purchase action শুধু 'purchases'
    // পারমিশনেই গেটেড (campaigns-এর 'promotions' না) — এটা সত্যিকারের
    // একটা purchase order তৈরি করে, campaigns.* রুটের থেকে ভিন্ন।
    Route::middleware(['perm:purchases', 'feature:season_campaigns'])->group(function () {
        Route::post('seasons/{season}/stock-plan/draft-purchases', [SeasonController::class, 'draftPurchases'])->name('seasons.draftPurchases');
    });

    Route::middleware(['perm:purchases', 'feature:suppliers'])->group(function () {
        Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers');
        Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');
        Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
        Route::post('suppliers/{supplier}/payments', [SupplierPaymentController::class, 'store'])->name('suppliers.payments.store');
        Route::post('suppliers/{supplier}/due', [SupplierController::class, 'addDue'])->name('suppliers.due');
        Route::post('suppliers/{supplier}/merge', [SupplierController::class, 'merge'])->name('suppliers.merge');
        Route::post('supplier-returns', [SupplierReturnController::class, 'store'])->name('supplierReturns.store');
    });

    // New Valance (shoe_quick): every route of that account, behind its own feature middleware — see routes/shoe.php
    require __DIR__.'/shoe.php';
});

/**
 * Payment gateway webhook/callback — genuinely public: bKash/Nagad/
 * SSLCommerz call these with no session, no CSRF token, and no shop
 * context of their own (see GatewayWebhookController's docblock for how
 * tenancy gets resolved anyway). Both names point at the same handler —
 * SSLCommerz uses the webhook (IPN) and callback (success/fail/cancel
 * redirect) separately, bKash/Nagad only ever hit the callback one — but
 * the handler is idempotent either way, so nothing depends on exactly
 * which route a given provider happens to call.
 */
Route::withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
    ->match(['get', 'post'], 'payment-gateway/{provider}/webhook', [GatewayWebhookController::class, 'webhook'])->name('gateway.webhook');
Route::withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
    ->match(['get', 'post'], 'payment-gateway/{provider}/callback', [GatewayWebhookController::class, 'callback'])->name('gateway.callback');
