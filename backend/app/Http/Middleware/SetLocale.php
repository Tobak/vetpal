<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Messages in the UI language: the Angular app sends X-Locale (en|el|es|it);
 * otherwise the browser's Accept-Language decides.
 */
class SetLocale
{
    public const LOCALES = ['en', 'el', 'es', 'it'];

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::asked($request) ?? $request->getPreferredLanguage(self::LOCALES) ?? 'en');

        return $next($request);
    }

    /**
     * The language the page that sent this was in, where it said: the app's
     * X-Locale, or the `locale` field of a form the browser posts itself (the
     * login forms, which no header rides on). Null where it said nothing — a
     * browser's Accept-Language is a guess, not a choice.
     */
    public static function asked(Request $request): ?string
    {
        foreach ([$request->header('X-Locale'), $request->input('locale')] as $locale) {
            if (in_array($locale, self::LOCALES, true)) {
                return $locale;
            }
        }

        return null;
    }
}
