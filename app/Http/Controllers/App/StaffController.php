<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Owner-managed cashier accounts, gated behind the `cashier_management`
 * feature (Starter tier never reaches these routes at all — see the
 * `feature:cashier_management` middleware group in routes/web.php).
 *
 * Above that, `shops.staff_limit` caps how many cashier accounts a shop
 * may hold: Business tier is meant to stop at a 2nd staff account,
 * Ultimate at 10 (see the pricing flyer — "২য় স্টাফ অ্যাকাউন্ট" vs
 * "সর্বোচ্চ ১০টি স্টাফ অ্যাকাউন্ট"). It's a plain nullable integer, not a
 * tier flag, deliberately — admin can raise or lower it per shop from
 * Admin/Shops/Edit.vue regardless of package for a negotiated deal,
 * exactly the flexibility asked for. A shop with it left null falls
 * back to DEFAULT_STAFF_CAP (the Business default). The cap only ever
 * blocks *creating* a new cashier past the limit — it never touches
 * cashiers a shop already has, even if a later admin edit lowers the
 * limit below the current count.
 *
 * The owner decides exactly which app sections (config/staff_permissions.php)
 * each cashier can reach; every one of those sections is enforced
 * server-side by the `perm:<key>` middleware on the relevant routes, not
 * just hidden in the nav, the same way shop-level `feature:<key>` gates
 * work for admin grants.
 */
class StaffController extends Controller
{
    /** Fallback cap when a shop's `staff_limit` is null — the Business-tier default. */
    public const DEFAULT_STAFF_CAP = 2;

    /**
     * `User` uses StampsTenantOnCreate (not the full tenant-scoping trait —
     * login must be able to find a user by phone across all shops before a
     * tenant is known), so route-model-binding here does NOT auto-scope.
     * Every method must verify shop ownership explicitly before touching
     * the record — this is exactly that check.
     */
    private function assertOwnedByCurrentShop(User $staff): void
    {
        abort_unless($staff->shop_id === Tenancy::id(), 404);
    }

    public function index()
    {
        $shop = Shop::whereKey(Tenancy::id())->first();
        $count = User::where('shop_id', Tenancy::id())->where('role', 'staff')->count();

        return Inertia::render('App/Staff/Index', [
            'cashiers' => User::where('shop_id', Tenancy::id())->where('role', 'staff')->orderBy('name')->get(),
            'staffPermissions' => config('staff_permissions'),
            'cashierCount' => $count,
            'cashierLimit' => $shop->staff_limit ?? self::DEFAULT_STAFF_CAP,
            'discountLimitOn' => $shop->hasFeature('discount_limit'),
        ]);
    }

    public function store(Request $request)
    {
        $shopId = Tenancy::id();
        $shop = Shop::whereKey($shopId)->first();
        $limit = $shop->staff_limit ?? self::DEFAULT_STAFF_CAP;
        $current = User::where('shop_id', $shopId)->where('role', 'staff')->count();

        if ($current >= $limit) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'name' => "আপনার প্যাকেজে সর্বোচ্চ {$limit} জন স্টাফ যোগ করা যাবে। বেশি দরকার হলে অ্যাডমিনের সাথে যোগাযোগ করুন।",
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'min:4'],
            'max_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('staff_permissions')))],
        ]);

        $created = User::create([
            'shop_id' => $shopId,
            'name' => $data['name'],
            'phone' => $data['phone'],
            'password' => $data['password'],
            'role' => 'staff',
            'permissions' => $data['permissions'] ?? [],
            ...($shop->hasFeature('discount_limit') ? ['max_discount_percent' => $data['max_discount_percent'] ?? 0] : []),
            'lang' => $shop->lang,
        ]);
        \App\Support\Activity::log('staff.create', "স্টাফ যোগ: {$created->name}", $created, ['permissions' => $created->permissions]);

        return back()->with('success', 'স্টাফ যোগ হয়েছে।');
    }

    public function update(Request $request, User $staff)
    {
        $this->assertOwnedByCurrentShop($staff);
        abort_if($staff->role !== 'staff', 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($staff->id)],
            'password' => ['nullable', 'string', 'min:4'],
            'max_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('staff_permissions')))],
        ]);

        $staff->update([
            'name' => $data['name'],
            'phone' => $data['phone'],
            // 'sometimes' above means an edit that doesn't send permissions[]
            // at all (e.g. a name/phone-only save) leaves the staff member's
            // permissions untouched. A real incident: every partial staff
            // edit was silently wiping the stored list to [] (2026-11-23).
            ...(array_key_exists('permissions', $data) ? ['permissions' => $data['permissions']] : []),
            ...(! empty($data['password']) ? ['password' => $data['password']] : []),
            // feature discount_limit: only a form that actually sent the field changes it (a name/phone-only save keeps the limit)
            ...($request->exists('max_discount_percent') && Shop::whereKey(Tenancy::id())->first()?->hasFeature('discount_limit') ? ['max_discount_percent' => $data['max_discount_percent'] ?? 0] : []),
        ]);
        \App\Support\Activity::log('staff.update', "স্টাফ আপডেট: {$staff->name}", $staff, ['permissions' => $staff->permissions, 'password_changed' => ! empty($data['password'])]);

        return back()->with('success', 'স্টাফের তথ্য আপডেট হয়েছে।');
    }

    public function destroy(User $staff)
    {
        $this->assertOwnedByCurrentShop($staff);
        abort_if($staff->role !== 'staff', 404);

        $staff->delete();

        return back()->with('success', 'স্টাফ মুছে ফেলা হয়েছে।');
    }
}
