<?php

namespace Tests\Feature\Support;

use App\Support\PushTransport;
use App\Support\WebPushTransport;
use Tests\Concerns\FakePushTransport;
use Tests\TestCase;

/**
 * What the container hands out as a push transport.
 *
 * Two things are worth a test here, and both are about the suite rather than
 * about the app: that the real binding is the real class (a provider that
 * forgot it would leave nothing sending anything in production, and every
 * test would still pass, because every test has the fake), and that
 * Tests\TestCase does replace it — no test may touch the network, and this
 * is the one class in VetPal that would.
 */
class WebPushTransportTest extends TestCase
{
    public function test_a_test_is_always_handed_the_recorder(): void
    {
        $this->assertInstanceOf(FakePushTransport::class, app(PushTransport::class));
    }

    public function test_the_applications_own_binding_is_the_real_one(): void
    {
        // The binding the provider registered, before Tests\TestCase replaced
        // the instance: asking the provider's own factory is the only way to
        // see it without undoing the protection above for everything after.
        $this->app->forgetInstance(PushTransport::class);

        $this->assertInstanceOf(WebPushTransport::class, app(PushTransport::class));
    }

    public function test_it_is_built_from_the_configured_key_pair(): void
    {
        $this->app->forgetInstance(PushTransport::class);
        config(['webpush.public_key' => 'a-public-key', 'webpush.private_key' => 'a-private-key',
            'webpush.subject' => 'mailto:someone@vetpal.net', 'webpush.ttl' => 3600]);

        // Built per resolution, so a changed key pair is picked up rather than
        // frozen into a singleton at boot.
        $this->assertInstanceOf(WebPushTransport::class, app(PushTransport::class));
        $this->assertNotSame(app(PushTransport::class), app(PushTransport::class));
    }
}
