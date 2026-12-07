<?php

namespace App\Services;

use App\Support\SmsText;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place VetPal speaks to the SMS provider: greeksms.gr's HTTP
 * interface (httpgreeksms.pdf), one POST per message.
 *
 * It is the SMS half of what App\Mail\OwnerNotice is to an email, and it is
 * held to the same rule: it reports whether the message was handed over, and
 * nothing else. What is said, who may be told and what it costs are decided
 * before it is called (App\Services\NotifyService, App\Support\Notifiable,
 * App\Services\SmsService) — nothing here knows about an appointment, an
 * owner or a clinic's credit.
 *
 * Four things about that interface are worth knowing, three of them learnt
 * from it rather than from its manual:
 *
 *   the answer is one line, «<id> UR:<username>» for a message it took and
 *     «Error:<number>» for one it refused. The id in the manual is a number
 *     and the id it gives today is a uuid, so nothing here reads it as
 *     anything but a word; it goes to the log and no further, there being
 *     nothing in VetPal that could ask about it afterwards.
 *   the numbered errors have drifted since the manual was written (an
 *     unusable number answers 10 where the manual says 4), so REFUSALS names
 *     the ones worth naming and an unknown number is still a refusal.
 *   the manual's history address answers 403, so a message is handed over
 *     and that is the whole of what we can know about it. Whether it was
 *     delivered we cannot ask, exactly as with an email. Its balance address
 *     answers 403 too, but only as a folder: `credits/index.php` on the same
 *     host answers the bare number the manual promises (§7, measured
 *     2026-12-07), which is what credits() asks.
 *   the text goes out in **UTF-8** (config/sms.php), although that manual
 *     asks for iso-8859-7: Greek sent in iso-8859-7 is refused today with
 *     the very «Error:10» its table calls a bad recipient number, and the
 *     same message in UTF-8 is taken. Measured, not assumed.
 *
 * Without a username and a password there is no provider at all: send() is
 * never called (NotifyService asks configured() first), the clinic's message
 * is counted and the row marked as it always was, and nothing leaves. That is
 * also what keeps the tests off the network: nothing in .env.testing
 * configures this.
 */
class SmsGateway
{
    /**
     * Whether and where SMS go [354]: optional, so the class can still be made
     * with `new` (its unit test does), and asked for on first use.
     */
    public function __construct(private ?DeliveryService $delivery = null) {}

    /** The provider's numbered refusals, as far as they are documented (§3,3) — for the log, never for the clinic. */
    private const REFUSALS = [
        1 => 'the username or the password',
        2 => 'the sender field',
        3 => 'the message, or no recipient at all',
        4 => 'the recipient number',
        5 => 'our own credit with the provider has run out',
        6 => 'the sender type',
        7 => 'the sender type against the sender field',
        8 => 'no recipient',
        9 => 'a character the sender field may not hold',
        // Undocumented, and it is two things: a number it cannot use, and a
        // message it cannot read (Greek in iso-8859-7 answers this). Which is
        // the whole reason nothing here trusts the numbering.
        10 => 'the recipient number, or a message it could not read',
    ];

    /** Whether there is a provider to send through at all. */
    public function configured(): bool
    {
        return $this->account() !== null;
    }

    /**
     * Whether a message handed over now would leave [354]: a provider, and the
     * administrator's switches letting it — on, and either to real mobiles or
     * to a test number `.env` names. Asked by NotifyService before sending,
     * which then treats «not sending» exactly as «no provider».
     */
    public function sending(): bool
    {
        return $this->configured() && ! $this->delivery()->blocked('sms');
    }

    /**
     * Hand one message to the provider, to $to — a mobile with its country
     * code and no plus or zeroes in front of it, as
     * App\Support\Notifiable::smsNumber writes one. True when the provider
     * took it; false when it refused, when it could not be reached, or when
     * there is no provider configured at all — and the caller then leaves the
     * clinic's own count and the row alone, since a message that did not go
     * is not a message.
     *
     * The reason goes to the log rather than to the clinic, which can do
     * nothing with a provider's error number.
     */
    public function send(string $to, string $text): bool
    {
        $account = $this->account();
        if ($account === null || $this->delivery()->blocked('sms')) {
            return false;
        }
        $text = $this->intendedFor($to).$text;
        $to = $this->redirect() ?? $to;
        if ($to === '' || $text === '') {
            return false;
        }
        try {
            $answer = trim($this->ask($account, $to, SmsText::fit($text, SmsText::ONE_MESSAGE)));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return $this->took($answer, $to);
    }

    /**
     * What is left of **our** account with the provider (§7 of the manual) —
     * the messages VetPal as a whole can still send, which is no clinic's
     * figure: those are SmsService's counters. For the administration panel
     * alone. Null with no provider configured, and null when the provider
     * could not be asked or answered anything but a number («Error:1» for the
     * account): a figure we do not have is not a zero.
     */
    public function credits(): ?float
    {
        $account = $this->account();
        if ($account === null) {
            return null;
        }
        try {
            $answer = trim(Http::withHeaders(['User-Agent' => 'VetPal/1.0 (+https://vetpal.net)'])
                ->asForm()
                // The provider's TLS handshake has been seen taking 12 s, past
                // the client's own 10 s to connect; nobody waits on this one.
                ->connectTimeout((int) config('sms.timeout', 15))
                ->timeout((int) config('sms.timeout', 15))
                ->post(rtrim((string) config('sms.url'), '/').'/credits/index.php', [
                    'username' => $account['username'],
                    'pass' => $account['password'],
                ])
                ->throw()
                ->body());
        } catch (Throwable $e) {
            // Asked every minute while the panel is open: a warning, not a
            // reported exception per minute of a provider being down.
            Log::warning('SMS: the provider could not be asked for its balance', ['error' => $e->getMessage()]);

            return null;
        }
        if (preg_match('/^\d+(?:\.\d+)?$/', $answer) !== 1) {
            Log::warning('SMS: the provider answered no balance', ['answer' => mb_substr($answer, 0, 40)]);

            return null;
        }

        return (float) $answer;
    }

    /**
     * The POST itself. The body is built by hand rather than handed to
     * asForm(), because the text is not UTF-8 by then: it is the charset the
     * provider reads, and the form has to say so for the euro sign to arrive.
     * The User-Agent says who is calling, as every client of ours does.
     */
    private function ask(array $account, string $to, string $text): string
    {
        $charset = (string) config('sms.charset', 'ISO-8859-7');
        $body = http_build_query([
            'username' => $account['username'],
            'pass' => $account['password'],
            'numbers' => $to,
            'senderid' => SmsText::bytes((string) config('sms.sender.id'), $charset),
            'sender_type' => (string) config('sms.sender.type'),
            'message' => SmsText::bytes($text, $charset),
        ], '', '&', PHP_QUERY_RFC1738);

        return Http::withHeaders(['User-Agent' => 'VetPal/1.0 (+https://vetpal.net)'])
            ->withBody($body, 'application/x-www-form-urlencoded; charset='.mb_strtolower($charset))
            ->timeout((int) config('sms.timeout', 15))
            ->post((string) config('sms.url'))
            ->throw()
            ->body();
    }

    /**
     * Whether that answer means the message was taken. «Error:<number>» is a
     * refusal, with the reason written to the log where we know it; anything
     * else carries the provider's own id for the message, which is logged and
     * forgotten.
     */
    private function took(string $answer, string $to): bool
    {
        if (preg_match('/^Error:\s*(\d+)/i', $answer, $found) === 1) {
            $code = (int) $found[1];
            Log::warning('SMS refused by the provider', [
                'code' => $code,
                'reason' => self::REFUSALS[$code] ?? 'a reason it does not document',
                'to' => $to,
            ]);

            return false;
        }
        if ($answer === '') {
            Log::warning('SMS: the provider answered nothing', ['to' => $to]);

            return false;
        }
        Log::info('SMS handed over', ['id' => strtok($answer, " \t"), 'to' => $to]);

        return true;
    }

    /**
     * The account, or null while there is none: both halves have to be there,
     * since a username without a password is a refusal waiting to happen
     * rather than a provider.
     *
     * @return array{username: string, password: string}|null
     */
    private function account(): ?array
    {
        $username = trim((string) config('sms.username'));
        $password = (string) config('sms.password');

        return $username === '' || $password === '' ? null : ['username' => $username, 'password' => $password];
    }

    /**
     * The one mobile every message goes to while this is being developed, or
     * null once that setting is cleared and the owners are written to
     * (config/sms.php — the SMS half of mail.to.address).
     */
    private function redirect(): ?string
    {
        // The administrator's «test» sends to the number .env names, written for
        // the provider as an owner's is (DeliveryService::testDestination);
        // «real», or nothing chosen with no number in .env, sends to the owner's.
        return $this->delivery()->redirect('sms');
    }

    private function delivery(): DeliveryService
    {
        return $this->delivery ??= app(DeliveryService::class);
    }

    /**
     * «[6973000000] » in front of the text while everything goes to one
     * mobile, so a phone full of them still says who each was for — what
     * App\Support\OutgoingMail::intendedFor puts in front of a subject. It
     * costs the message those characters, which is why the whole thing is cut
     * to one message again after it is added.
     */
    private function intendedFor(string $to): string
    {
        return $this->redirect() !== null && $to !== '' ? "[$to] " : '';
    }
}
