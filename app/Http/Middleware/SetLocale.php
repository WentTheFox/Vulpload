<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Signed-in users get their saved language, everyone else the best match of their Accept-Language header. */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $languages = array_keys(config('vulpload.languages'));
        $lang = Auth::user()?->lang;
        if (! in_array($lang, $languages, true)) {
            $lang = $request->getPreferredLanguage($languages) ?? config('app.locale');
        }
        App::setLocale($lang);

        return $next($request);
    }
}
