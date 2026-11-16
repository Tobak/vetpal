<?php

namespace App\Support;

/**
 * What actually puts a push on the wire.
 *
 * There is one real implementation (App\Support\WebPushTransport) and it is
 * the only place in VetPal that touches the web-push library. This interface
 * exists so that **no test touches the network** (SKILLS §6): the container
 * binds the real one, and Tests\TestCase binds a recording fake, exactly as
 * it binds an UncompromisedVerifier that answers "fine" for every password.
 *
 * @see App\Services\PortalPushService
 */
interface PushTransport
{
    /**
     * Send them all, and say what happened to each.
     *
     * Nothing here throws: a device that cannot be reached is a fact about
     * that device, not a failure of the clinic's save, and the caller is
     * already running after the response has gone out.
     *
     * @param  list<PushMessage>  $messages
     * @return list<PushResult> one per message, in no promised order
     */
    public function send(array $messages): array;
}
