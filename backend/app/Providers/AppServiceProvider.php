<?php

namespace App\Providers;

use App\Services\DeliveryService;
use App\Services\RecordService;
use App\Support\PushTransport;
use App\Support\Registry;
use App\Support\Tenant;
use App\Support\WebPushTransport;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;

class AppServiceProvider extends ServiceProvider
{
    /** Seconds to wait for the breached-password check before letting the password through. */
    private const PWNED_TIMEOUT = 3;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request, so dropdown labels are cached for that request only.
        $this->app->scoped(RecordService::class);
        // Whose clinic queries are about: one per app instance (each request, each test).
        $this->app->scoped(Tenant::class);
        // Whether and where messages go [354], read once per request.
        $this->app->scoped(DeliveryService::class);
        // The breached-password check (App\Support\PasswordPolicy) asks
        // haveibeenpwned.com for a hash prefix. Its own default wait is half a
        // minute, which would hold up saving a password when the service is slow
        // or we are offline; a few seconds is plenty, and a check that doesn't
        // answer lets the password through rather than locking anyone out.
        $this->app->bind(UncompromisedVerifier::class, fn ($app) => new NotPwnedVerifier($app->make(Http::class), self::PWNED_TIMEOUT));
        // What puts a push on the wire (App\Services\PortalPushService). Bound
        // through its interface for the same reason as the verifier above: a
        // test swaps in one that records instead of one that calls out, and no
        // test ever touches the network (SKILLS §6).
        $this->app->bind(PushTransport::class, fn () => new WebPushTransport(
            (string) config('webpush.public_key'),
            (string) config('webpush.private_key'),
            (string) config('webpush.subject'),
            (int) config('webpush.ttl'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Registry::checkIdentifiers();
    }
}
