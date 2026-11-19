<?php

namespace App\Services;

use App\Repositories\SettingRepository;
use App\Support\Notifiable;
use Throwable;

/**
 * **Whether VetPal's messages go out, and to whom** [354] — the administrator's
 * two switches per channel, email and SMS:
 *
 *   on       — whether anything leaves at all;
 *   to       — `real`: to the owners' (and colleagues') own addresses and
 *              mobiles; `test`: every message to the one test destination
 *              `.env` names (MAIL_TO_ADDRESS, SMS_TO_NUMBER).
 *
 * Kept in `settings` beside maintenance, so they are the administrator's to
 * change from the panel without touching a server. `.env` now only says
 * **where** test messages go; whether they go there is decided here.
 *
 * **Nothing chosen is today's behaviour**: on, and `test` exactly when `.env`
 * names a test destination — so deploying this changes nothing until somebody
 * flips a switch. A `test` chosen with **no** test destination in `.env` sends
 * nothing rather than falling through to real people: the one mistake this
 * must never make is writing to an owner while somebody believes it is not.
 *
 * Read by the two places every message passes through: every email at
 * Laravel's own MessageSending (App\Listeners\ApplyDelivery — password resets,
 * invitations and owners' notices alike) and every SMS at
 * App\Services\SmsGateway. A message that is not sent leaves the app behaving
 * as when no SMS provider is configured: the clinic's count and the row move
 * as if it had gone, and the log says it did not.
 */
class DeliveryService
{
    public const CHANNELS = ['email', 'sms'];

    public const TARGETS = ['real', 'test'];

    /** @var array<string, string|null> */
    private array $read = [];

    public function __construct(private SettingRepository $settings) {}

    /** Whether this channel sends at all. Unset is on. */
    public function on(string $channel): bool
    {
        return $this->setting("{$channel}_on") !== '0';
    }

    /**
     * Where this channel sends: what the administrator chose, or — never
     * chosen — `test` while `.env` names a test destination and `real`
     * otherwise, which is exactly how it behaved before there was a switch.
     */
    public function target(string $channel): string
    {
        $chosen = $this->setting("{$channel}_to");
        if (in_array($chosen, self::TARGETS, true)) {
            return $chosen;
        }

        return $this->testDestination($channel) !== null ? 'test' : 'real';
    }

    /** Whether nothing of this channel may leave: off, or `test` with nowhere to send it. */
    public function blocked(string $channel): bool
    {
        return ! $this->on($channel) || ($this->target($channel) === 'test' && $this->testDestination($channel) === null);
    }

    /** The one destination every message of this channel goes to instead, or null for its own. */
    public function redirect(string $channel): ?string
    {
        return $this->target($channel) === 'test' ? $this->testDestination($channel) : null;
    }

    /** The test destination `.env` names for this channel, or null. */
    public function testDestination(string $channel): ?string
    {
        if ($channel === 'email') {
            $address = trim((string) config('mail.test_to.address'));

            return $address === '' ? null : $address;
        }
        $number = trim((string) config('sms.to.number'));
        if ($number === '') {
            return null;
        }

        // Written for the provider as an owner's is, with its country code.
        return Notifiable::smsNumber($number) ?? (preg_replace('/\D+/', '', $number) ?: null);
    }

    /**
     * Change one channel. Only what is given changes; anything that is not a
     * channel or a target is refused by the caller's validation before here.
     */
    public function set(string $channel, ?bool $on = null, ?string $to = null): void
    {
        if ($on !== null) {
            $this->settings->set("{$channel}_on", $on ? '1' : '0');
            unset($this->read["{$channel}_on"]);
        }
        if ($to !== null) {
            $this->settings->set("{$channel}_to", $to);
            unset($this->read["{$channel}_to"]);
        }
    }

    /**
     * Both channels as the panel draws them.
     *
     * @return array<string, array{on: bool, to: string, chosen: bool, test_destination: string|null, blocked: bool}>
     */
    public function state(): array
    {
        $state = [];
        foreach (self::CHANNELS as $channel) {
            $state[$channel] = [
                'on' => $this->on($channel),
                'to' => $this->target($channel),
                'chosen' => in_array($this->setting("{$channel}_to"), self::TARGETS, true),
                'test_destination' => $this->testDestination($channel),
                'blocked' => $this->blocked($channel),
            ];
        }

        return $state;
    }

    /**
     * A setting, read once per request. Where there is no database to ask (a
     * command before migrating), nothing is chosen — today's behaviour.
     */
    private function setting(string $key): ?string
    {
        if (! array_key_exists($key, $this->read)) {
            try {
                $this->read[$key] = $this->settings->get($key);
            } catch (Throwable) {
                $this->read[$key] = null;
            }
        }

        return $this->read[$key];
    }
}
