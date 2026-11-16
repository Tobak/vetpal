<?php

namespace Tests\Unit\Support;

use App\Console\Commands\PushKeys;
use App\Support\PushMessage;
use App\Support\WebPushTransport;
use Tests\TestCase;

/**
 * The one place that touches the web-push library.
 *
 * What is checked here is what VetPal is answerable for and the library is
 * not: that nothing throws out of it whatever it is handed, and that a
 * message it never managed to send comes back as a **failure** and not as a
 * dead device — the difference being whether the owner's row is deleted.
 *
 * Nothing here reaches the network. The key pair is nonsense, which is
 * exactly the case that must not blow up in a clinic's face, and the list of
 * messages is empty wherever one would otherwise be sent.
 */
class WebPushTransportTest extends TestCase
{
    public function test_nothing_at_all_is_nothing_at_all(): void
    {
        $this->assertSame([], $this->transport()->send([]));
    }

    public function test_a_key_pair_the_library_refuses_fails_every_message_and_kills_no_device(): void
    {
        $results = $this->transport('not-a-key', 'nor-is-this')->send([$this->message(3), $this->message(4)]);

        $this->assertCount(2, $results);
        foreach ($results as $result) {
            $this->assertFalse($result->sent);
            // The configuration is wrong, not the device: the row stays.
            $this->assertFalse($result->gone);
        }
        $this->assertSame([3, 4], array_map(fn ($r) => $r->id, $results));
    }

    public function test_every_message_is_answered_for_even_when_nothing_went(): void
    {
        $results = $this->transport()->send([$this->message(1), $this->message(2), $this->message(3)]);

        // One result per message, whatever happened — the caller stamps what
        // went and drops what is gone, and a silence would be neither.
        $this->assertSame([1, 2, 3], array_map(fn ($r) => $r->id, $results));
    }

    /**
     * A real key pair gets **past** the constructor.
     *
     * Which is the whole point of handing the library an HTTP client instead
     * of letting php-http/discovery hunt for one: finding no PSR-18 client it
     * throws out of the constructor, and this class turns that into «every
     * message failed» with nothing but a line in the log to show for it. It
     * was found on the server, where a scratch install without Guzzle did
     * exactly that.
     *
     * Nothing goes over the network. The device's key is deliberately
     * malformed, so the message fails while being **encrypted** — before any
     * request exists — and the flush then has nothing to send. A constructor
     * that had thrown would say 'vapid' for it instead.
     */
    public function test_a_real_key_pair_gets_past_the_constructor(): void
    {
        $pair = PushKeys::makePair();
        $this->assertNotNull($pair, 'openssl would not make a key pair');

        $transport = new WebPushTransport($pair['publicKey'], $pair['privateKey'], 'mailto:test@vetpal.net', 60);
        $results = $transport->send([new PushMessage(1, 'https://push.example.test/a', 'not-a-key', 'nor-this', '{}')]);

        $this->assertCount(1, $results);
        $this->assertFalse($results[0]->sent);
        $this->assertNotSame('vapid', $results[0]->reason, 'the library could not be constructed at all');
        $this->assertFalse($results[0]->gone, 'our own bad input is not a dead device');
    }

    private function transport(string $public = '', string $private = ''): WebPushTransport
    {
        return new WebPushTransport($public, $private, 'mailto:test@vetpal.net', 86400);
    }

    private function message(int $id): PushMessage
    {
        return new PushMessage($id, "https://push.example.test/$id", 'p256dh', 'auth', '{"body":"x"}');
    }
}
