<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('web')
                ->prefix('admin')
                ->name('admin.')
                ->group(__DIR__.'/../routes/admin.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->web(append: [
            \App\Http\Middleware\SetLocaleFromUser::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\SetLocaleFromUser::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
        ]);

        $middleware->statefulApi();

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'super.admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'shop' => \App\Http\Middleware\EnsureShopUser::class,
            'subscription' => \App\Http\Middleware\CheckSubscriptionActive::class,
            'sales.mode' => \App\Http\Middleware\CheckSalesMode::class,
            'api.subscription' => \App\Http\Middleware\EnsureApiShopActive::class,
            'feature' => \App\Http\Middleware\EnsureFeatureEnabled::class,
            'perm' => \App\Http\Middleware\EnsureUserPermission::class,
            'owner' => \App\Http\Middleware\EnsureOwner::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every error a shop user or admin can hit — missing record, no
        // permission, expired session, or a genuine server crash — must show
        // a branded, Bengali, explained page instead of Laravel's raw/blank
        // default. Without this, an Inertia XHR that errors just leaves the
        // UI sitting there with nothing visible happening.
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            $status = $response->getStatusCode();

            // 422 — every abort(422, '…') in this app is a deliberately
            // written Bengali business-rule message (stock short, shift
            // already open, plan already exists, …). For an Inertia visit,
            // falling through here rendered Symfony's bare English "Oops!
            // An Error Occurred" page inside Inertia's error modal and the
            // actual message never reached the user — seen live on the sale
            // page (void/installment sheet). Redirect back with the message
            // as a flash error instead: AppLayout's and AdminLayout's
            // existing flash.error toast watchers display it on every page.
            // Deliberately scoped to requests carrying the X-Inertia header:
            // plain JSON/fetch callers (POS checkout reads data.message)
            // and ValidationException responses (422 with an `errors` bag,
            // not an HttpException) keep their exact current behavior.
            if ($status === 422
                && $request->header('X-Inertia')
                && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return back()->with('error', $exception->getMessage() ?: 'অনুরোধটি সম্পন্ন করা যায়নি — আবার চেষ্টা করুন।');
            }

            if (! in_array($status, [419, 403, 404, 429, 500, 503], true)) {
                return $response;
            }

            // An unexpected server error gets a short reference the owner can
            // read out and an admin can grep for: the log line carries who,
            // which shop, which page and the real cause. Before this a 500
            // only said "error code 500" — nothing to trace it by.
            $incident = null;
            if ($status === 500) {
                $incident = strtoupper(\Illuminate\Support\Str::random(6));
                \Illuminate\Support\Facades\Log::error("[incident {$incident}] ".get_class($exception).': '.\Illuminate\Support\Str::limit($exception->getMessage(), 300), [
                    'incident' => $incident,
                    'user_id' => \Illuminate\Support\Facades\Auth::guard('web')->id(),
                    'shop_id' => \Illuminate\Support\Facades\Auth::guard('web')->user()?->shop_id,
                    'url' => $request->method().' '.$request->path(),
                    'at' => basename($exception->getFile()).':'.$exception->getLine(),
                ]);
            }
            $generic = match ($status) {
                419 => 'সেশনের মেয়াদ শেষ হয়ে গেছে — আবার চেষ্টা করুন।',
                403 => $exception->getMessage() ?: 'এই কাজের অনুমতি নেই।',
                404 => 'যা খুঁজছেন তা পাওয়া যায়নি — মুছে ফেলা হয়ে থাকতে পারে।',
                429 => 'অনেক চেষ্টা হয়ে গেছে, একটু পর আবার চেষ্টা করুন।',
                default => 'সার্ভারে সাময়িক সমস্যা হয়েছে। একটু পর আবার চেষ্টা করুন।',
            };

            // Plain JSON/fetch callers (POS checkout, barcode lookup) need a
            // JSON body back, not an HTML/Inertia page or a followed
            // redirect, so their existing error handling (data.message)
            // keeps working. 419 used to be handled separately above,
            // unconditionally redirecting — bypassing this check entirely
            // — before this check even existed for it. Root-caused live via
            // POS checkout's own comment: a raw fetch() follows that
            // redirect() silently (fetch defaults to redirect:'follow') and
            // lands on a normal 200 HTML page instead of ever seeing an
            // error, which is exactly what surfaced as "session expired"
            // during checkout with no clear trigger — the CSRF token going
            // stale on a long-open POS tab is a real, occasional thing;
            // silently eating the resulting error was the actual bug.
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $generic.($incident ? " (রেফারেন্স: {$incident})" : ''), 'incident' => $incident], $status);
            }

            if ($status === 419) {
                // withInput so a form that happened to hit this (most
                // commonly: a login page left open/stale for a long time
                // before being submitted) doesn't also lose what was
                // already typed — never the password itself, which has no
                // business round-tripping through a flashed session value.
                // See docs/SESSION_FIX.md.
                return back()->with('error', $generic)->withInput($request->except(['password', '_token']));
            }

            // Never forward a raw framework/DB exception message to the
            // browser for 404/429/500/503 — a "no query results for model
            // [App\Models\Product] 91" or a SQL error can leak internal
            // structure. 403s are always our own deliberately-written
            // abort(403, '...') messages, so those are safe to show as-is.
            return Inertia::render('Error', [
                'status' => $status,
                'message' => $status === 403 ? $exception->getMessage() : null,
                'incident' => $incident,
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();
