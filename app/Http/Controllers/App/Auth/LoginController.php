<?php

namespace App\Http\Controllers\App\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\LoginRequest;
use App\Models\SiteSetting;
use App\Support\DefaultLandingRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class LoginController extends Controller
{
    public function create(Request $request)
    {
        return Inertia::render('App/Auth/Login', [
            'subscriptionExpired' => $request->session()->get('subscription_expired', false),
            'signupEnabled' => SiteSetting::current()->signup_enabled,
        ]);
    }

    public function store(LoginRequest $request)
    {
        $request->authenticate();
        $request->session()->regenerate();

        $user = Auth::guard('web')->user();

        if (! $user->shop || ! $user->shop->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors(['login' => __('Your subscription is inactive. Please contact the admin.')]);
        }

        // New Valance (shoe_quick) only: the login page quietly pre-loads the POS screen (app.js prefetchSellPage), which leaves "/app/pos" as the session's
        // intended URL — so a login always jumped past the shop's button dashboard. That automatic one is dropped for this shop; a real deep link still works.
        if ($user->shop->hasFeature('shoe_quick') && rtrim((string) parse_url((string) $request->session()->get('url.intended'), PHP_URL_PATH), '/') === '/app/pos') {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route(DefaultLandingRoute::for($user)));
    }

    public function destroy(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
