<?php

use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StatefulApi;
use App\Support\ClearCachedFiles;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Cookie/session authentication for the Angular app (same origin),
        // including CSRF protection via the XSRF-TOKEN cookie. Sanctum's own
        // middleware is swapped, in its own place in the group, for the one
        // that also reads the session of a request carrying our cookie and no
        // referrer — a shared file opened in a new tab (App\Http\Middleware\StatefulApi).
        $middleware->statefulApi();
        $middleware->replaceInGroup('api', EnsureFrontendRequestsAreStateful::class, StatefulApi::class);
        // There is no login page here (the Angular app has it): a request without a session
        // gets 401 JSON — also a file opened in a new tab, which doesn't ask for JSON.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : (string) config('app.base'));
        $middleware->api(prepend: [SetLocale::class]);
        // «This browser's cache was cleared once» (App\Support\ClearCachedFiles): a
        // flag, not a secret, read as it was written.
        $middleware->encryptCookies(except: [ClearCachedFiles::COOKIE]);
        // Global, so every response gets the headers — also 401s from the auth check,
        // which stops a request before route-group middleware would run.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The API always answers in JSON, and never with internal details in production.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        // A login form left open until its token went stale: back to the login page,
        // which asks for a fresh one, rather than Laravel's "page expired". By the time
        // a callback is asked, the mismatch has become a 419 HttpException.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $request->routeIs('login.form')) {
                return null;
            }
            $base = (string) $request->input('base', '/');
            $base = rtrim(preg_match('#^/(?!/)[A-Za-z0-9._~\-/]*$#', $base) ? $base : '/', '/').'/';

            return new RedirectResponse($base.'login?failed=stale');
        });
    })->create();
