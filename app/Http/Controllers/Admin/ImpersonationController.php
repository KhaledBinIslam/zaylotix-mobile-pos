<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\AdminActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lets an admin log in AS a shop's owner for support/troubleshooting,
 * without needing that owner's password. The admin's own 'admin' guard
 * session is untouched (it's a separate guard/session key from 'web'), so
 * stopping impersonation always lands back in the admin panel already
 * logged in — never a surprise re-login.
 */
class ImpersonationController extends Controller
{
    public function start(Request $request, Shop $shop)
    {
        $owner = $shop->users()->where('role', 'owner')->first();

        // A counter / branch (New Valance Branch 1, 2) has no login of its own: its business is run by the HEAD OFFICE's owner, who switches between
        // the counters. "View as" on a counter therefore logs in as that owner and opens the counter, exactly as if they had picked it in the header.
        $branchToOpen = null;
        if (! $owner && $shop->parent_shop_id) {
            $owner = Shop::withoutGlobalScopes()->find($shop->parent_shop_id)?->users()->where('role', 'owner')->first();
            $branchToOpen = $owner ? $shop->id : null;
        }

        if (! $owner) {
            return back()->withErrors(['shop' => 'এই দোকানের কোনো owner ইউজার পাওয়া যায়নি।']);
        }

        $admin = Auth::guard('admin')->user();
        AdminActivity::log('impersonate.start', "Admin '{$admin->name}' started impersonating shop '{$shop->name}'.", $shop, ['owner_id' => $owner->id]);

        $request->session()->put('impersonating_admin_id', $admin->id);
        Auth::guard('web')->login($owner);
        // never carry a counter chosen in an earlier impersonation over to the next shop
        $request->session()->forget('active_branch_id');
        if ($branchToOpen) {
            $request->session()->put('active_branch_id', $branchToOpen);
        }
        $request->session()->regenerate();

        return redirect()->route('app.home');
    }

    public function stop(Request $request)
    {
        $adminId = $request->session()->get('impersonating_admin_id');
        if (! $adminId) {
            return redirect()->route('app.home');
        }

        $shop = Auth::guard('web')->user()?->shop;
        // logoutCurrentDevice(), NOT logout(): logout() cycles the user's
        // remember_token in the database, which silently invalidated the
        // real owner's remember-me cookie on EVERY phone they were logged
        // in on, each time an admin stopped viewing their shop — Baby Park's
        // "logged out again and again" (2026-11-24). Only this admin
        // browser's impersonation session has to end.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->forget(['impersonating_admin_id', 'active_branch_id']);
        $request->session()->regenerate();

        if ($shop) {
            AdminActivity::log('impersonate.stop', "Stopped impersonating shop '{$shop->name}'.", $shop);
        }

        return redirect()->route('admin.shops.index');
    }
}
