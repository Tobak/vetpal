<?php

namespace App\Support;

/**
 * One push on its way to one device: where it goes, the keys it is encrypted
 * with, and what it says.
 *
 * It stands between App\Services\PortalPushService and whichever transport
 * actually sends it (App\Support\PushTransport), so neither the service nor
 * the tests have to know anything of Minishlink\WebPush's own classes.
 *
 * `$id` is the subscription row this came from, carried along so that a
 * device the push service has given up on can be deleted by the report that
 * says so — the report itself knows only an endpoint.
 */
final class PushMessage
{
    public function __construct(
        public readonly int $id,
        public readonly string $endpoint,
        public readonly string $p256dh,
        public readonly string $auth,
        public readonly string $payload,
    ) {}
}
