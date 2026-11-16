<?php

namespace App\Support;

/**
 * What became of one push.
 *
 * Only two answers matter to the caller. `$gone` is the push service saying
 * the subscription is dead (404 or 410 — the browser was reinstalled, the
 * user cleared their site data, the device is no more): that row is deleted,
 * because nothing will ever be delivered through it again. Anything else that
 * failed is a bad moment — the service was down, the network was — and the
 * row stays; the reason goes to the log and nothing is said to anybody.
 */
final class PushResult
{
    public function __construct(
        public readonly int $id,
        public readonly bool $sent,
        public readonly bool $gone = false,
        public readonly string $reason = '',
    ) {}
}
