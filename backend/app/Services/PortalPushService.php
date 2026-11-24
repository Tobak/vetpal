<?php

namespace App\Services;

use App\Repositories\PushSubscriptionRepository;
use App\Repositories\RecordRepository;
use App\Support\AppUrl;
use App\Support\PortalNews;
use App\Support\PushMessage;
use App\Support\PushTransport;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Telling an animal's owner on their own device, the moment their clinic
 * does something they would want to know.
 *
 * It is the other half of what the portal already does. An open portal tab
 * polls and says «a new appointment has been booked for you»
 * (frontend/src/app/portal/portal-watch.ts) — and that is all there has been:
 * close the tab and nothing reaches anybody. The clinic can write to them,
 * but only one message at a time and only by pressing a button
 * (App\Services\NotifyService). This sends itself.
 *
 * Everything pushed is about **one animal**, which is why there is one way
 * in: a piece of news is a pet, a kind, a day and a tag, and who to tell
 * follows from the pet. Three rules hold it, and every one of them is a rule
 * about not widening what the portal is:
 *
 *   A push reaches exactly who the portal would show the row to. The devices
 *     are found by the (clinic, owner) pair joined to the address on the
 *     owner's row (App\Repositories\PushSubscriptionRepository::forOwner),
 *     which is the one link there has ever been between a clinic's records
 *     and a portal account, and a closed practice reaches nobody.
 *   A push says only what the portal would show them: the pet's name, the
 *     clinic's name, a day and an hour (App\Support\PortalNews).
 *   A push is never a reason for a clinic's save to fail or to wait. The
 *     message is built while the request is still here — the owner's language
 *     and the portal's address both need it — and handed over inside
 *     `defer()`, which runs it after the response has gone out. Nothing
 *     throws from there, and nothing is said to the clinic either way: a vet
 *     pressing Save is not told about an owner's phone.
 *
 * The language is the **owner's own** (`portal_users.locale`), which is the
 * one thing this can do that an email to them cannot: nothing on a clinic's
 * owner row says what language they read, so App\Mail\OwnerNotice is written
 * in the clinic's (App\Support\OutgoingMail). A portal account chose one.
 *
 * With no VAPID keys configured the whole thing is off and every call here
 * returns having done nothing (config/webpush.php).
 */
class PortalPushService
{
    public function __construct(
        private PushSubscriptionRepository $devices,
        private RecordRepository $records,
        private PushTransport $transport,
    ) {}

    /** Whether push is configured at all; without a key pair nothing is sent and no card is drawn. */
    public static function enabled(): bool
    {
        return trim((string) config('webpush.public_key')) !== ''
            && trim((string) config('webpush.private_key')) !== '';
    }

    /** The public half, for a browser about to subscribe; '' when the feature is off. */
    public static function publicKey(): string
    {
        return self::enabled() ? trim((string) config('webpush.public_key')) : '';
    }

    /**
     * Tell whoever reads this animal's records in the portal.
     *
     * Silent in every case that is not news to anybody: push switched off, a
     * row whose pet has been deleted (`on_delete` => 'set null' — the name it
     * kept is enough to read the record by and not enough to find an owner,
     * which is right: there is no animal any more), an owner with no portal
     * account, an owner whose devices are all gone, a closed clinic.
     *
     * @param  string  $kind  one of App\Support\PortalNews's constants
     * @param  string  $when  the day, or the day and hour, as stored; '' where the news has no date
     * @param  string  $tag  what makes this news *this* news — the record it is
     *                       about, so that «booked», «moved» and «off» replace one
     *                       another in the tray instead of stacking up and leaving
     *                       an owner reading an hour that has since changed
     */
    public function aboutPet(string $patientId, string $kind, string $when, string $tag): void
    {
        if (! self::enabled() || $patientId === '') {
            return;
        }
        $pet = $this->records->find('patients', $patientId);
        $owner = (string) ($pet['owner_id'] ?? '');
        if ($owner === '') {
            return;
        }
        $clinic = Tenant::id();
        $devices = $this->devices->forOwner($clinic, $owner);
        if ($devices === []) {
            return;
        }
        // The address of the page to open, worked out here and not in the
        // service worker: App\Support\AppUrl is already the one place that
        // knows where the portal lives, and it needs the request to say so.
        $url = AppUrl::portal('pets/'.$clinic.'/'.rawurlencode($patientId));
        $pet = (string) ($pet['name'] ?? '');

        $messages = [];
        $payloads = [];
        foreach ($devices as $device) {
            $locale = is_string($device->locale ?? null) ? $device->locale : '';
            $clinicName = (string) ($device->clinic ?? '');
            // Two phones of one reader share a language: the words are made once.
            $key = $locale.'|'.$clinicName;
            $payloads[$key] ??= $this->payload($kind, $pet, $when, $tag, $clinicName, $url, $locale);
            $messages[] = new PushMessage(
                id: (int) $device->id,
                endpoint: (string) $device->endpoint,
                p256dh: (string) $device->p256dh,
                auth: (string) $device->auth,
                payload: $payloads[$key],
            );
        }

        defer(fn () => $this->deliver($messages));
    }

    /**
     * Tell an owner about their order from the portal: ready to collect, or
     * declined. It names no animal and nothing that was ordered — the clinic's
     * name in the title and one line — and opens the portal's orders page.
     * Silent in the same cases as aboutPet(), and for an order whose owner
     * row has since been deleted.
     *
     * @param  string  $kind  one of PortalNews::orderKinds()
     */
    public function aboutOrder(string $ownerId, string $kind, string $tag): void
    {
        if (! self::enabled() || $ownerId === '') {
            return;
        }
        $clinic = Tenant::id();
        $devices = $this->devices->forOwner($clinic, $ownerId);
        if ($devices === []) {
            return;
        }
        $url = AppUrl::portal('shop');

        $messages = [];
        $payloads = [];
        foreach ($devices as $device) {
            $locale = is_string($device->locale ?? null) ? $device->locale : '';
            $clinicName = (string) ($device->clinic ?? '');
            $key = $locale.'|'.$clinicName;
            $payloads[$key] ??= (string) json_encode([
                'kind' => $kind,
                'title' => $clinicName !== '' ? $clinicName : (string) config('app.name'),
                'body' => self::orderLine($kind, $locale),
                'url' => $url,
                'tag' => $tag,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $messages[] = new PushMessage(
                id: (int) $device->id,
                endpoint: (string) $device->endpoint,
                p256dh: (string) $device->p256dh,
                auth: (string) $device->auth,
                payload: $payloads[$key],
            );
        }

        defer(fn () => $this->deliver($messages));
    }

    /** The one line about an order, in the reader's own language. */
    public static function orderLine(string $kind, string $locale): string
    {
        $lang = $locale !== '' ? $locale : null;

        return match ($kind) {
            PortalNews::ORDER_READY => __('Your order is ready to collect', [], $lang),
            PortalNews::ORDER_DECLINED => __('Your clinic cannot fill your order', [], $lang),
            default => __('There is news about your order', [], $lang),
        };
    }

    /**
     * Hand them over and tidy up after. A device the push service says is
     * gone (404 or 410 — the browser reinstalled, the site data cleared) is
     * deleted, because nothing will ever be delivered through it again;
     * anything else that failed was a bad moment and the row stays.
     *
     * @param  list<PushMessage>  $messages
     */
    private function deliver(array $messages): void
    {
        try {
            $sent = [];
            $not = [];
            foreach ($this->transport->send($messages) as $result) {
                if ($result->gone) {
                    $this->devices->drop($result->id);
                    $not[] = $result->id.': gone';
                } elseif ($result->sent) {
                    $sent[] = $result->id;
                } else {
                    $not[] = $result->id.': '.($result->reason !== '' ? $result->reason : 'no reason given');
                }
            }
            $this->devices->stampSent($sent);
            if ($not !== []) {
                // The one thing this feature could not say about itself. A push
                // that fails throws nothing — the push service answers 403 for
                // a key pair that no longer matches what the device subscribed
                // with, 410 for a subscription it has dropped — and every one
                // of those was swallowed here, so «no notifications arrive»
                // was a question with nowhere to look. The device's row id and
                // the service's own word for it, and nothing else: not the
                // address, not the endpoint, not a word of what was being sent.
                logger()->warning('VetPal push not delivered — '.implode(', ', $not));
            }
        } catch (Throwable $e) {
            // After the response: there is nobody left to tell.
            report($e);
        }
    }

    /**
     * What the device shows, as JSON: a title, a line, where to go and what
     * it is about. The title is the **clinic's name** — an owner is a client
     * of however many practices, and «VetPal» on its own would not say which
     * one this is about.
     */
    private function payload(string $kind, string $pet, string $when, string $tag,
        string $clinic, string $url, string $locale): string
    {
        return (string) json_encode([
            'kind' => $kind,
            'title' => $clinic !== '' ? $clinic : (string) config('app.name'),
            'body' => self::line($kind, $pet, $when, $locale),
            'url' => $url,
            'tag' => $tag,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The one line of it, in the reader's own language.
     *
     * The animal's name is the clinic's data and is never translated, as
     * everywhere else here. Everything a reminder, a file or a prescription
     * is *about* is left out on purpose — the title of a reminder, the name
     * and kind of a document, the medicines — and the line says to come and
     * look instead.
     */
    public static function line(string $kind, string $pet, string $when, string $locale): string
    {
        $of = ['patient' => $pet, 'when' => self::when($when, $locale)];
        $lang = $locale !== '' ? $locale : null;

        return match ($kind) {
            PortalNews::BOOKED => __('New appointment for :patient: :when', $of, $lang),
            PortalNews::MOVED => __('The appointment for :patient has been moved to :when', $of, $lang),
            PortalNews::CALLED_OFF => __('The appointment for :patient on :when is off', $of, $lang),
            PortalNews::REMINDER => __(':patient is due for a visit on :when', $of, $lang),
            PortalNews::FILE => __('Your vet has shared a document for :patient', $of, $lang),
            PortalNews::PRESCRIPTION => __('Your vet has written a prescription for :patient', $of, $lang),
            PortalNews::DECLINED => __('Your clinic cannot take :when for :patient', $of, $lang),
            default => __('There is something new about :patient', $of, $lang),
        };
    }

    /**
     * The day, written as that language writes one («3 Δεκεμβρίου 2026»), and
     * the hour after it where the thing has one — isoFormat's own long date
     * and not a format of ours, because only the language knows where its
     * "de" goes (App\Mail\OwnerNotice does the same). A reminder is due on a
     * day and has no hour; the stored value says which it is.
     */
    private static function when(string $when, string $locale): string
    {
        $when = trim($when);
        if ($when === '') {
            return '';
        }
        try {
            $at = CarbonImmutable::parse($when);
        } catch (Throwable) {
            return '';
        }
        $day = $at->locale($locale !== '' ? $locale : app()->getLocale())->isoFormat('LL');

        return mb_strlen($when) <= 10 ? $day : $day.', '.$at->format('H:i');
    }
}
