<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\ScreenGuide;
use App\Models\Shop;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\WorkPeriod;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $shopUser = Auth::guard('web')->user();
        $admin = Auth::guard('admin')->user();

        return [
            ...parent::share($request),
            // The CSRF token CHANGES at login (session()->regenerate() issues a new one) but the open page's
            // <meta csrf-token> keeps the pre-login value, so the first raw fetch() after logging in got a 419
            // and the POS reloaded itself with the cart sheet popped open. The client copies this into the
            // meta tag on every navigation (app.js), so it is always the session's current token.
            'csrf_token' => fn () => csrf_token(),
            'auth' => [
                'user' => $shopUser,
                'admin' => $admin,
            ],
            'shop' => fn () => $shopUser ? Tenancy::shop()?->toArrayForUser($shopUser) : null,
            // Phase 40 (docs/CUSTOMIZATION_AUDIT.md কারণ ৩) — the deployed
            // frontend build's version (Inertia's own manifest hash). The
            // client captures it at load, re-checks it when the app comes
            // back to the foreground (VersionCheckController), and shows a
            // "নতুন সংস্করণ এসেছে" banner on mismatch — never a forced
            // reload (sw.js v4 incident). Also shown at the bottom of the
            // More page so a phone's running version can be read off-screen.
            'assetVersion' => $this->version($request),
            // owner-only -- the branch switcher in AppLayout's header. Null
            // for a shop with no branches (every shop today, unchanged) or
            // for a staff account (always fixed to one branch, never sees
            // this at all). See BranchController + Tenancy::id().
            'branches' => fn () => $this->branchList($shopUser),
            // when an admin is impersonating this shop's owner, every
            // page carries this so AppLayout can show a persistent
            // "you're viewing as X — exit" banner that's never mistakable
            // for the owner's own normal session
            'impersonating' => fn () => $request->session()->has('impersonating_admin_id')
                ? ['adminName' => Admin::find($request->session()->get('impersonating_admin_id'))?->name]
                : null,
            'features' => fn () => $shopUser ? Tenancy::shop()?->featureKeys()->values() : [],
            // true only when a memo can really go out through the Cloud API right now; otherwise the memo button keeps opening wa.me
            'whatsappInvoiceApi' => fn () => $shopUser
                && Tenancy::shop()?->hasFeature('whatsapp_api_invoice')
                && \App\Support\WhatsappInvoice::credentialsFor(Tenancy::id()) !== null,
            // admin-managed per-screen "how do I do this" hints -- keyed by
            // screen_key so HowToHint.vue can look its own up; a screen with
            // nothing set here just renders nothing, see ScreenGuide/admin panel
            'guides' => fn () => $shopUser
                ? ScreenGuide::where('is_active', true)->get(['screen_key', 'text_bn', 'text_en'])->keyBy('screen_key')
                : null,
            // "A Zaylotix product" credit shown on every printed memo/label —
            // falls back to plain text (see the Vue templates) until an
            // admin actually uploads one, so this is never a broken <img>
            'platformLogoUrl' => fn () => SiteSetting::current()->logo_url,
            'notifications' => fn () => $shopUser ? [
                'unread_count' => $shopUser->unreadNotifications()->count(),
                'items' => $shopUser->notifications()->latest()->limit(15)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'title' => $n->data['title'] ?? '',
                    'message' => $n->data['message'] ?? '',
                    'whatsapp_url' => $n->data['whatsapp_url'] ?? null,
                    'read' => $n->read_at !== null,
                    'created_at' => $n->created_at->diffForHumans(),
                ])->values(),
            ] : null,
            // entirely optional shift/cash-drawer tracking — null on every
            // page for a shop that's never opened one, so AppLayout's banner
            // simply doesn't render and nothing else changes
            'activeWorkPeriod' => fn () => $shopUser ? WorkPeriod::whereNull('closed_at')->with('openedByUser:id,name')->first() : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // one-shot list WhatsappBulkController::importContacts() hands
                // back so the bulk-send page can pre-select exactly the
                // contacts that import just touched, without needing its own
                // dedicated Inertia response shape
                'importedCustomerIds' => fn () => $request->session()->get('importedCustomerIds'),
                // ArticleController::store()'s one-shot result, read by
                // App/Articles/Create.vue's post-submit success banner —
                // same "flash a value the generic success/error pair can't
                // carry" pattern as importedCustomerIds above
                'productId' => fn () => $request->session()->get('productId'),
                'productBarcode' => fn () => $request->session()->get('productBarcode'),
            ],
        ];
    }

    /** Every branch in the same business as $shopUser's own (home) shop, including the main shop itself — null if there's only one (nothing to switch between) or the user isn't an owner. */
    private function branchList(?User $shopUser): ?array
    {
        if (! $shopUser || $shopUser->role !== 'owner') {
            return null;
        }

        $homeShop = Shop::withoutGlobalScopes()->find($shopUser->shop_id);
        if (! $homeShop) {
            return null;
        }

        $rootId = $homeShop->parent_shop_id ?? $homeShop->id;
        $siblings = Shop::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('id', $rootId)->orWhere('parent_shop_id', $rootId))
            ->orderBy('id')
            ->get(['id', 'name', 'area', 'parent_shop_id']);

        if ($siblings->count() < 2) {
            return null;
        }

        $activeId = Tenancy::id();

        return $siblings->map(fn (Shop $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'area' => $s->area,
            'active' => $s->id === $activeId,
        ])->values()->all();
    }
}
