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
        $locale = $request->header('X-Locale');
        if (! in_array($locale, self::LOCALES, true)) {
            $locale = $request->getPreferredLanguage(self::LOCALES) ?? 'en';
        }
        app()->setLocale($locale);

        return $next($request);
    }
}
