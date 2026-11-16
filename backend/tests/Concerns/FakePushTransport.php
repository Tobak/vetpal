<?php

namespace Tests\Concerns;

use App\Support\PushMessage;
use App\Support\PushResult;
use App\Support\PushTransport;

/**
 * The transport every test gets instead of the real one (Tests\TestCase, via
 * Tests\Concerns\RecordsPushes): it records what it was handed and sends
 * nothing anywhere. No test touches the network (SKILLS §6), and a push is
 * an HTTPS request to a browser maker's service.
 *
 * It answers that everything went, unless a test has said an endpoint is
 * `gone` or has `failed` — which is how the one rule worth checking on this
 * side is checked: a dead subscription's row is deleted and a failed one's
 * is kept.
 */
class FakePushTransport implements PushTransport
{
    /** @var list<PushMessage> every message handed over, in order */
    public array $sent = [];

    /** @var array<string, bool> endpoint => the push service says it is gone for good */
    public array $gone = [];

    /** @var array<string, bool> endpoint => it failed, but the device is not gone */
    public array $failed = [];

    /**
     * @param  list<PushMessage>  $messages
     * @return list<PushResult>
     */
    public function send(array $messages): array
    {
        $results = [];
        foreach ($messages as $message) {
            $this->sent[] = $message;
            $gone = $this->gone[$message->endpoint] ?? false;
            $failed = $gone || ($this->failed[$message->endpoint] ?? false);
            $results[] = new PushResult($message->id, ! $failed, gone: $gone, reason: $failed ? 'test' : '');
        }

        return $results;
    }
}
