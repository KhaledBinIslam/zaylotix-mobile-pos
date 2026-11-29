<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side messages (validation errors above all) follow the language of the PERSON, like the screens do.
 *
 * The app's configured locale is 'bn' (APP_LOCALE) but there was no lang/ folder, so every rule message fell back to
 * English: a Bengali owner got "The amount field is required." in the middle of a Bengali form (stability audit
 * 2026-11-28). lang/bn/validation.php now exists — which would turn EVERYONE's messages Bengali, including users who
 * chose English. This keeps each person in their own language, in the order the screens use (users.lang, then the shop's
 * language, then Bengali — useI18n.js). The admin panel and the token API keep English, exactly as before.
 * Only the TRANSLATOR is switched: app()->setLocale() would also flip Carbon (month names, diffForHumans, digits).
 */
class SetLocaleFromUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('admin', 'admin/*') || $request->is('api/*')) {
            $lang = 'en';
        } else {
            $user = $request->user('web');
            $lang = $user?->lang ?: $user?->shop?->lang ?: 'bn';
        }
        app('translator')->setLocale($lang === 'en' ? 'en' : 'bn');

        return $next($request);
    }
}
