<?php

namespace App\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * The real transport: the one place in VetPal that touches the web-push
 * library (minishlink/web-push).
 *
 * The protocol itself is not ours to invent — a push is encrypted to the
 * device's own key (RFC 8291) and signed with our VAPID key (RFC 8292), and
 * the browser refuses anything else — so the library does that part and this
 * class does the two things that are VetPal's own business: saying which
 * encoding we mean, and turning a report into the one question the caller
 * asks of it (is this device gone?).
 *
 * `aes128gcm` is passed on every subscription on purpose. The library still
 * defaults to the historic `aesgcm` for input that does not say, and that
 * one is the pre-standard encoding some browsers accepted years ago; the
 * standard one is what every browser that can subscribe today expects.
 *
 * Nothing here throws. It runs after the response has gone out
 * (App\Services\PortalPushService defers it), so there is nobody left to tell
 * and nothing that could be put right by failing.
 */
class WebPushTransport implements PushTransport
{
    /**
     * How long one push may take, and how long we wait to be let in at all.
     *
     * Short on purpose. Nobody is waiting on the answer — the clinic's
     * response has already gone out — so the only thing a long wait buys is a
     * held Apache worker, and the news is worth little by the time a service
     * that has hung for a minute comes back. The push service keeps the
     * message for `ttl` anyway once it has taken it.
     */
    private const TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 5;

    /** @var array<string, string> the VAPID pair and who we are */
    private array $vapid;

    private int $ttl;

    public function __construct(string $publicKey, string $privateKey, string $subject, int $ttl)
    {
        $this->vapid = ['subject' => $subject, 'publicKey' => $publicKey, 'privateKey' => $privateKey];
        $this->ttl = $ttl;
    }

    /**
     * @param  list<PushMessage>  $messages
     * @return list<PushResult>
     */
    public function send(array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        try {
            // The HTTP client is **handed over**, not discovered. Left to
            // php-http/discovery the library hunts for a PSR-18 client among
            // the installed packages, and finding none it throws — so an
            // unrelated change to composer.json would turn every push off with
            // nothing but a line in the log to show for it. Guzzle is a hard
            // requirement of laravel/framework and is a PSR-18 client itself,
            // so there is nothing to hunt for.
            //
            // The timeouts are the other half, and they matter more here than
            // they look: this runs inside `defer()`, which is after the
            // response but still in the same process — under mod_php that is
            // an Apache worker held open. Guzzle's own default is to wait for
            // ever, so a push service that hangs would tie workers up one per
            // save until the clinic's site stopped answering.
            $client = new Client([
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'http_errors' => false,
            ]);
            $factory = new HttpFactory;
            $push = new WebPush(['VAPID' => $this->vapid], ['TTL' => $this->ttl],
                $client, $factory, $factory);
        } catch (Throwable $e) {
            // A key pair the library refuses: nothing can be sent, and it is the
            // configuration that is wrong rather than any one device.
            report($e);

            return array_map(fn (PushMessage $m) => new PushResult($m->id, false, reason: 'vapid'), $messages);
        }

        // The endpoint is what a report is named by, so that is how each one is
        // found again; a device subscribed twice under one account cannot
        // happen (endpoint_hash is unique), so the map is one to one.
        $byEndpoint = [];
        foreach ($messages as $message) {
            $byEndpoint[$message->endpoint] = $message->id;
            try {
                $push->queueNotification(
                    new Subscription($message->endpoint, $message->p256dh, $message->auth, ContentEncoding::aes128gcm),
                    $message->payload,
                );
            } catch (Throwable $e) {
                report($e);
            }
        }

        $results = [];
        $reported = [];
        try {
            foreach ($push->flush() as $report) {
                $id = $byEndpoint[$report->getEndpoint()] ?? null;
                if ($id === null) {
                    continue;
                }
                $reported[$id] = true;
                $results[] = new PushResult($id, $report->isSuccess(),
                    gone: $report->isSubscriptionExpired(), reason: $report->isSuccess() ? '' : $report->getReason());
            }
        } catch (Throwable $e) {
            report($e);
        }

        // Anything the flush never got to — it threw part way, or the queueing
        // itself did — is a failure and not a dead device: the row stays.
        foreach ($messages as $message) {
            if (! isset($reported[$message->id])) {
                $results[] = new PushResult($message->id, false, reason: 'not sent');
            }
        }

        return $results;
    }
}
