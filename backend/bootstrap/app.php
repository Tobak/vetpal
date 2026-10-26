<?php

use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Cookie/session authentication for the Angular app (same origin),
        // including CSRF protection via the XSRF-TOKEN cookie.
        $middleware->statefulApi();
        // There is no login page here (the Angular app has it): a request without a session
        // gets 401 JSON — also a file opened in a new tab, which doesn't ask for JSON.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/vetpal/');
        $middleware->api(prepend: [SetLocale::class]);
        // Global, so every response gets the headers — also 401s from the auth check,
        // which stops a request before route-group middleware would run.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The API always answers in JSON, and never with internal details in production.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
