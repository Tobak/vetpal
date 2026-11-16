<?php

namespace Tests\Concerns;

use App\Repositories\PushSubscriptionRepository;
use App\Support\PushMessage;
use App\Support\PushTransport;
use Illuminate\Support\Facades\DB;

/**
 * Push notifications in a test: a transport that records instead of one that
 * calls out, and a key pair that exists only here.
 *
 * Tests\TestCase binds the recorder for **every** test, the same way it binds
 * an UncompromisedVerifier that says every password is fine: nothing in the
 * suite may touch the network (SKILLS §6), and a push is an HTTPS request to
 * a browser maker's service.
 *
 * Push itself stays switched **off** by default — there are no keys, which is
 * also how a fresh checkout and the server run until someone configures a
 * pair — so a test about anything else never has to think about it. A test
 * that is about push calls `pushIsOn()` first.
 */
trait RecordsPushes
{
    /** The recorder bound into this test's app; `pushed()` is what went out. */
    protected FakePushTransport $pushes;

    /** Bind the recorder. Tests\TestCase calls this for every test. */
    protected function recordPushes(): void
    {
        $this->pushes = new FakePushTransport;
        $this->app->instance(PushTransport::class, $this->pushes);
    }

    /**
     * Switch the feature on for this test, with a key pair that is nobody's:
     * App\Services\PortalPushService reads the config and does nothing at all
     * without one, and nothing here ever signs with it. Deferred work runs
     * inline as well, since every push is handed over inside `defer()` and a
     * test wants to see it happen.
     */
    protected function pushIsOn(): void
    {
        config([
            'webpush.public_key' => 'BTestKeyNotARealOneOnlyLongEnoughToLookLikeOneAndNothingEverSignsWithIt0000000000000',
            'webpush.private_key' => 'test-private-key-nothing-signs-with-it',
            'webpush.subject' => 'mailto:test@vetpal.net',
        ]);
        $this->withoutDefer();
    }

    /**
     * A device of this portal account, listed. The endpoint is what makes one
     * row one device, so a test wanting two passes two.
     */
    protected function aDevice(int $portalUserId, string $endpoint = 'https://push.example.test/a'): int
    {
        app(PushSubscriptionRepository::class)->put($portalUserId, $endpoint, 'p256dh-key', 'auth-secret');

        return (int) DB::table('portal_push_subscriptions')
            ->where('endpoint_hash', hash('sha256', $endpoint))->value('id');
    }

    /**
     * What was handed over, in order.
     *
     * @return list<PushMessage>
     */
    protected function pushed(): array
    {
        return $this->pushes->sent;
    }

    /**
     * The payloads of everything handed over, decoded, in order.
     *
     * @return list<array<string, mixed>>
     */
    protected function pushedPayloads(): array
    {
        return array_map(fn (PushMessage $m) => (array) json_decode($m->payload, true), $this->pushes->sent);
    }
}
