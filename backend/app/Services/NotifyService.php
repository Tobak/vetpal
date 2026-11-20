<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\OwnerNotice;
use App\Models\User;
use App\Repositories\NotifyRepository;
use App\Support\Notifiable;
use App\Support\OutgoingMail;
use App\Support\Registry;
use App\Support\SmsText;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Telling an animal's owner about an appointment, or about one occurrence of
 * a reminder — by SMS or by email, from the calendar and the dashboard.
 *
 * Each channel keeps its own stamp on the row (sms_sent_at, email_sent_at),
 * so both ends can see what the owner has already heard and send it again on
 * purpose rather than by accident. Sending again overwrites the stamp: it is
 * the last time we told them, not the first.
 *
 * Nothing goes out about something that has already passed, nothing to an
 * owner who has said no to these messages (owners.notify, both channels at
 * once), and nothing where the owner can't be reached that way — no email means no email, an
 * email the owner hasn't confirmed means no email either
 * (App\Services\OwnerEmailService), and no Greek or Cypriot mobile number
 * means no SMS (App\Support\Notifiable, which the calendar and the dashboard
 * ask as well, so a button that would be refused is never offered in the
 * first place).
 *
 * An SMS is counted against what the clinic has (App\Services\SmsService);
 * email is in every plan and costs nothing (plans.txt). Both really go out
 * from here: the email to the clinic's own mail server (App\Mail\OwnerNotice
 * over SMTP) and the SMS to the provider (App\Services\SmsGateway). Where
 * there is no provider configured at all, an SMS is counted and the row
 * marked and nothing leaves — which is what VetPal did before one was
 * connected, and what it still does in the tests.
 *
 * The order never changes: the message is handed over **before** the row is
 * marked, so a clinic is never shown a tick for an email that bounced off its
 * own mail server or an SMS the provider would not take. One that can't be
 * sent is said so plainly — a single one as a 422, a day's worth as a count
 * of what didn't go — and the row stays as it was, ready for the button to be
 * pressed again.
 *
 * An SMS has one more turn to it, because it costs: it is counted before it
 * is handed over, so that nothing is ever sent the clinic cannot pay for, and
 * given back (SmsService::giveBack) when the provider refuses it — a message
 * that never left is not one the clinic has sent.
 *
 * A whole day's worth goes out at once from the dashboard's two buttons
 * (sendAll), and pending() is what they say they will do before they are
 * pressed: the same rules, counted rather than sent.
 *
 * And when something is called off — an appointment cancelled or deleted —
 * the owner can be told that too, but only one who has already been told
 * about it some way: offer() is what the question before it may put, and
 * calledOff() what it does once the record is gone (nothing left to mark).
 */
class NotifyService
{
    /** Record IDs are at most this long (App\Support\Registry::ID_LENGTH); a notification's is a number. */
    private const MAX_ID = 30;

    /**
     * How far a day's sending reaches into the reminders: **every day the
     * dashboard's Notifications list shows** [307], which is that day and the
     * week ahead of it (NotificationService::SHOW_DAYS_BEFORE).
     *
     * Not a number of its own, on purpose. It was five days of its own until
     * [307] — a reminder being a thing to book, which wants a few days'
     * notice — and the three requests that settled this went: make the lists
     * the sending's windows [305], give the reminders list its week back
     * [306], now send over that week too. Which is one rule, and so one
     * constant: an owner is written to about every reminder the clinic can see
     * on the day it is reading. The list is still what the week is for, so the
     * const lives there and this is the derivation.
     */
    public const REMINDER_DAYS_AHEAD = NotificationService::SHOW_DAYS_BEFORE;

    /**
     * And how far it reaches into the appointments: that day and the next.
     * An owner told on the morning of it can do nothing with the message —
     * the one thing a reminder is for, "I can't come, can we move it?", needs
     * the day in hand if the hour is to be given to somebody else — and the
     * later in the day the button is pressed the fewer of that day's are left
     * to tell at all, the hours already gone falling away by themselves
     * (App\Support\Notifiable). It costs no extra messages: the stamps are
     * the row's own, so an appointment told today is simply no longer pending
     * tomorrow, and each one still goes out exactly once.
     *
     * The dashboard's Upcoming appointments list is these two days as well
     * [305], and all of them: it used to be the next ten whenever they fell,
     * which both hid appointments the button was about to write about and
     * showed ones it would not.
     */
    public const APPOINTMENT_DAYS = 2;

    public function __construct(
        private NotifyRepository $rows,
        private SmsService $sms,
        private SmsGateway $gateway,
    ) {}

    /**
     * Tell the owner about it through $channel ('sms' | 'email'): one SMS off
     * what the clinic has, or an email, and the row marked with the time.
     *
     * @return array{about: string, id: string, channel: string, sent_at: string, sms_left: int|null}
     *
     * @throws RecordException 404 an appointment or occurrence this clinic doesn't have, 422 past, out of reach, or malformed
     */
    public function send(User $user, mixed $channel, mixed $about, mixed $id): array
    {
        $key = is_string($id) || is_int($id) ? trim((string) $id) : '';
        if (! is_string($channel) || ! isset(NotifyRepository::CHANNELS[$channel])
            || ! is_string($about) || ! isset(NotifyRepository::ABOUT[$about])
            || $key === '' || mb_strlen($key) > self::MAX_ID) {
            throw new RecordException([__('Nothing to send: this is not an appointment or a reminder we know.')]);
        }
        // It has to be one of this clinic's, and it is read before anything is spent:
        // when it is due and how the owner can be reached decide whether it goes at all.
        $row = $this->rows->find($about, $key) ?? throw RecordException::notFound();
        if (Notifiable::hasPassed($row->due_at)) {
            throw new RecordException([__('That has already passed: nothing is sent about it now.')]);
        }
        // Their own say comes before how they could be reached (owners.notify).
        if (! Notifiable::wants($row->owner_notify ?? null)) {
            throw new RecordException([__('This owner does not want SMS or email notifications.')]);
        }
        if ($channel === 'sms' && ! Notifiable::bySms($row->owner_phone)) {
            throw new RecordException([__('This owner has no Greek or Cypriot mobile number, so no SMS can be sent.')]);
        }
        if ($channel === 'email' && ! Notifiable::hasEmail($row->owner_email)) {
            throw new RecordException([__('This owner has no email, so nothing can be sent by email.')]);
        }
        // An address only the clinic has vouched for: the owner is the one who can say
        // it is theirs, and until they have, nothing of ours goes there.
        if ($channel === 'email' && ! Notifiable::byEmail($row->owner_email, $row->owner_confirmed_email)) {
            throw new RecordException([__('This owner has not confirmed their email address yet, so nothing can be sent to it.')]);
        }
        // The SMS is counted first: one the clinic can't pay for is not sent, and
        // nothing is then marked as told to the owner. The email is handed over
        // first for the same reason — a message that didn't go is not a tick.
        $left = $channel === 'sms' ? $this->sms->spendOne($user) : null;
        if ($channel === 'sms' && ! $this->text($user, $about, $row)) {
            // Counted a moment ago for a message the provider would not take.
            $this->sms->giveBack($user->id);
            throw new RecordException([__('The SMS could not be sent. Please try again.')]);
        }
        if ($channel === 'email' && ! $this->deliver($user, $about, $row)) {
            throw new RecordException([__('The email could not be sent. Please try again.')]);
        }
        $at = now()->format('Y-m-d H:i:s');
        $this->rows->stamp($about, $key, $channel, $at);
        // Into the clinic's activity log [342]: who told whom, about what. An
        // appointment is a record with a card to open; a reminder's occurrence
        // is not, so it is named and nothing more.
        Acted::dispatch($channel === 'sms' ? 'told_sms' : 'told_email',
            $about === 'appointment' ? 'appointments' : null, $about === 'appointment' ? $key : null,
            trim(($row->patient ?? '').' · '.substr((string) ($row->due_at ?? ''), 0, 16), ' ·'),
            $row->detail ?? null);

        return [
            'about' => $about, 'id' => $key, 'channel' => $channel,
            'sent_at' => substr($at, 0, 16), 'sms_left' => $left,
        ];
    }

    /**
     * **How often anybody here has told an owner anything** [333] — the one
     * figure the other screens of a clinic need to know that they are behind.
     *
     * A clinic's people share its records, so a telling is somebody else's
     * act as often as it is this reader's: reception sends the day's
     * reminders while a vet has the calendar open, and that calendar went on
     * offering «Send» for messages already gone. There is nothing to push
     * with (no broadcasting, mod_php — SKILLS §3), so every page asks, on the
     * timer it already keeps for the badges (`GET /nav-counts`), and re-reads
     * its own payload only when this number has **moved**. While it has not,
     * which is nearly always, nobody pays for anything.
     *
     * The clinic's row and not the reader's (`clinicRow()`): what is being
     * said is «this practice told somebody», which is the same news for
     * everybody working there, and it costs an owner no query at all. The
     * value itself means nothing and is never shown — it is compared with the
     * last one this browser saw and with nothing else — which is why
     * `NotifyRepository::stamp` may bump it once per row of a whole day sent
     * at once without anybody having to care.
     */
    public function told(User $user): int
    {
        return (int) $user->clinicRow()->told_count;
    }

    /**
     * Hand one message to the mailer: to the owner's address, in the language
     * the clinic reads, from the clinic by name and with the clinic's own
     * address to reply to (App\Mail\OwnerNotice). False when it did not go —
     * the mail server refused it, or there isn't one — and the caller then
     * says so and leaves the row unmarked; the reason goes to the log, not to
     * the clinic, which can do nothing with an SMTP code.
     *
     * $kind is what the message is about: one of NotifyRepository::ABOUT's
     * keys, or 'called_off' for an appointment that is off.
     */
    private function deliver(User $user, string $kind, object $row): bool
    {
        try {
            Mail::to((string) $row->owner_email)
                ->locale(self::language($user))
                // By the practice's own name [330], not the account holder's:
                // the owner knows the clinic the appointment is at.
                ->send(new OwnerNotice($kind, $row, $user->clinicName(), (string) $user->email));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Hand one message to the SMS provider: to the owner's own mobile, as the
     * provider wants it written (App\Support\Notifiable::smsNumber), in the
     * language the clinic reads and cut to one message
     * (App\Support\SmsText). False when it did not go — the provider refused
     * it or could not be reached — and the caller then gives the clinic its
     * message back and says so; the reason goes to the log, not to the
     * clinic, which can do nothing with a provider's error number.
     *
     * True where there is no provider configured at all, and that is the one
     * place in VetPal where it is true without anything having gone: the
     * message is then counted and the row marked, exactly as before a
     * provider was connected. A clinic whose provider has been taken away
     * reads no different from one that never had one, which is the honest
     * answer — the alternative is a button that stops working with an error
     * nobody can act on.
     *
     * $kind is what the message is about: one of NotifyRepository::ABOUT's
     * keys, or 'called_off' for an appointment that is off.
     */
    private function text(User $user, string $kind, object $row): bool
    {
        // No provider, or the administrator's switches keeping SMS in [354]:
        // counted and marked as before a provider was connected, nothing leaves.
        if (! $this->gateway->sending()) {
            if ($this->gateway->configured()) {
                logger()->info('SMS not sent: sending is switched off.', ['about' => $kind]);
            }

            return true;
        }
        $to = Notifiable::smsNumber($row->owner_phone ?? null);

        return $to !== null
            && $this->gateway->send($to, SmsText::of($kind, $row, (string) $user->name, self::language($user)));
    }

    /**
     * The language the clinic reads, so that its owners are written to in it
     * as well — unless `mail.locale` names one, which writes every message in
     * that language while this is being developed (config/mail.php).
     */
    private static function language(User $user): string
    {
        return OutgoingMail::language($user->locale);
    }

    /**
     * Which channels the question before changing something may offer — before
     * an appointment is cancelled, deleted or moved: none at all unless the
     * owner has already been told about it some way, since there is no point
     * writing to them about a change to something they never heard of, and
     * then only the ones that can still reach them (App\Support\Notifiable, as
     * everywhere else). The app asks this to draw the question; it decides
     * nothing, and calledOff() holds a message to the same rules.
     *
     * $at is the time it is about to be moved to, for the question before a
     * move: what can reach the owner is then asked of that time rather than of
     * the stored one being left behind — an appointment moved out of this
     * morning into this afternoon is still worth writing about. Anything that
     * is not a date, or a date and a time, is ignored.
     *
     * @return array{sms: bool, email: bool}
     */
    public function offer(string $table, mixed $id, mixed $at = null): array
    {
        return self::channels($this->before($table, $id), self::when($at));
    }

    /**
     * The row the rules are asked about, read while it is still there: once an
     * appointment is deleted there is no owner left to find it by, so a delete
     * reads it first and tells them afterwards. Null for a table nothing is
     * ever sent about, or a row this clinic hasn't got.
     *
     * $onlyDue holds it to what a message is still due about — a cancelled
     * appointment is not (App\Repositories\NotifyRepository::find). Only a
     * card asks for that; the question before a change does not, cancelling
     * one being the very moment its owner is told.
     */
    public function before(string $table, mixed $id, bool $onlyDue = false): ?object
    {
        $about = Registry::get($table)['notify']['about'] ?? null;
        $key = is_string($id) || is_int($id) ? trim((string) $id) : '';

        return $about !== null && $key !== '' && mb_strlen($key) <= self::MAX_ID
            ? $this->rows->find($about, $key, $onlyDue)
            : null;
    }

    /**
     * What a saved record's own card draws its two buttons from: the thing the
     * owner is told about (`about` and `id`, as POST /notify/{channel} wants
     * them), when it is due, who it is about, when they were last told either
     * way, and whether each channel may be pressed at all — exactly the keys
     * the calendar and the dashboard send for their own rows
     * (App\Support\Notifiable), so a button on a card is the same button.
     *
     * Unlike offer(), this does not ask whether the owner has been told
     * before: a card is where the clinic tells them in the first place, not a
     * question about a change to something they already heard of. It does
     * hold to what a message is still due about, the same test a day's
     * sending uses (NotifyRepository::ABOUT): a cancelled appointment is not
     * reminded of, and a card must not offer what the calendar and the
     * dashboard don't — the one message still worth sending about it is that
     * it is off, which the cancel itself offered.
     *
     * Null for a table nothing is ever sent about, for a row this clinic
     * hasn't got, and for one no message is due about — the card then has no
     * such part at all rather than an empty one.
     *
     * @return array{about: string, id: string, due_at: string|null, patient: string|null, owner: string|null, detail: string|null, sms_sent_at: string|null, email_sent_at: string|null, can_sms: bool, can_email: bool, reach_sms: bool, reach_email: bool, email_unconfirmed: bool, opted_out: bool}|null
     */
    public function state(string $table, string $id): ?array
    {
        $about = Registry::get($table)['notify']['about'] ?? null;
        $row = $this->before($table, $id, true);
        if ($about === null || $row === null) {
            return null;
        }

        return [
            'about' => $about,
            'id' => trim($id),
            'due_at' => self::toMinute($row->due_at),
            // Who it is about, for the line over the buttons and for their tooltips.
            'patient' => $row->patient,
            'owner' => $row->owner,
            'detail' => $row->detail,
            'sms_sent_at' => self::toMinute($row->sms_sent_at),
            'email_sent_at' => self::toMinute($row->email_sent_at),
            ...Notifiable::state($row->due_at, $row->owner_email, $row->owner_confirmed_email, $row->owner_phone,
                Notifiable::wants($row->owner_notify ?? null)),
        ];
    }

    /** A stamp or a time as the buttons show one: to the minute, seconds dropped. */
    private static function toMinute(mixed $at): ?string
    {
        return $at === null || $at === '' ? null : substr((string) $at, 0, 16);
    }

    /**
     * Tell the owner that it is off, through each of $channels that may be
     * offered for it. $row is the record as it was read before it was deleted
     * (before()), so there is nothing left to mark — a cancelled appointment
     * is still there and is told about through send() like anything else.
     *
     * Nothing is refused here: it is off whatever becomes of the message, so a
     * channel that was never on offer is passed over, and an SMS there is
     * nothing left to pay for is reported rather than thrown — the record is
     * already deleted by then, and a thrown error would claim otherwise. One
     * the provider or the mail server would not take is reported the same
     * way, by naming the channel it didn't go by.
     *
     * @return array{sent: list<string>, unpaid: bool, failed: list<string>, sms_left: int|null}
     */
    public function calledOff(User $user, ?object $row, mixed $channels): array
    {
        $can = self::channels($row);
        $wanted = is_string($channels) ? explode(',', $channels) : [];
        $sent = [];
        $unpaid = false;
        $failed = [];
        foreach (array_keys(NotifyRepository::CHANNELS) as $channel) {
            if (! $can[$channel] || ! in_array($channel, $wanted, true)) {
                continue;
            }
            // Counted in the row's own numbers, one message at a time, exactly as
            // a single one is: what can't be paid for is not sent.
            if ($channel === 'sms' && ! $this->sms->spend($user->id)) {
                $unpaid = true;

                continue;
            }
            // $row is not null here: channels() offers nothing without one. Each
            // message is handed over before it is counted as gone, and an SMS the
            // provider refused is given back, exactly as a single one is.
            if ($channel === 'sms' && $row !== null && ! $this->text($user, 'called_off', $row)) {
                $this->sms->giveBack($user->id);
                $failed[] = $channel;

                continue;
            }
            if ($channel === 'email' && $row !== null && ! $this->deliver($user, 'called_off', $row)) {
                $failed[] = $channel;

                continue;
            }
            $sent[] = $channel;
        }

        return ['sent' => $sent, 'unpaid' => $unpaid, 'failed' => $failed,
            'sms_left' => in_array('sms', $sent, true) || $unpaid ? $this->sms->settings($user)['left'] : null];
    }

    /**
     * The two channels, each true only where the owner may be told about a
     * change to this: they have heard about it before (either way), the time
     * in question is still ahead, and that channel reaches them. That time is
     * $at where the record is being moved to another one, and the time the
     * record stands at otherwise.
     *
     * @return array{sms: bool, email: bool}
     */
    private static function channels(?object $row, ?string $at = null): array
    {
        if ($row === null || ($row->sms_sent_at === null && $row->email_sent_at === null)) {
            return ['sms' => false, 'email' => false];
        }
        $due = $at ?? $row->due_at;
        $wants = Notifiable::wants($row->owner_notify ?? null);

        return [
            'sms' => Notifiable::can('sms', $due, $row->owner_email, $row->owner_confirmed_email, $row->owner_phone, $wants),
            'email' => Notifiable::can('email', $due, $row->owner_email, $row->owner_confirmed_email, $row->owner_phone, $wants),
        ];
    }

    /**
     * A time the app says a record is being moved to, as the rules can read
     * it: "Y-m-d H:i(:s)" (the T of a datetime-local field allowed, as the
     * form sends it) or a date on its own. Null for anything else, a made-up
     * date like 2026-02-30 among them — the question is then asked of the
     * stored time, as it is everywhere else.
     */
    private static function when(mixed $at): ?string
    {
        $value = is_string($at) ? str_replace('T', ' ', trim($at)) : '';
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $time = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($time && $time->format($format) === $value) {
                return $value;
            }
        }

        return null;
    }

    /**
     * What a day's sending would come to, per channel: how many messages
     * would go by it, and how many would go by the other channel for the
     * owners it can't reach — the two numbers the dashboard's buttons and
     * their checkbox are drawn from, so each says what it will do before it
     * is pressed. With $vetId only that vet's, as the dashboard filtered to
     * one doctor shows and sends only theirs.
     *
     * The two windows are said separately — `appointments_until` and `until`
     * — because they are different lengths and the card names both.
     * `appointment_days` is how many days the first of them is, which the
     * appointments list heads itself with, being that window exactly [305].
     * The reminders' length is not here: it is the Notifications list's own
     * week, which the dashboard sends down beside its rows
     * (`notification_days`) and which this sending now reaches over whole
     * [307], so one number answers for the list and the button alike.
     *
     * @return array{date: string, appointments_until: string, until: string, appointment_days: int, sms: array{messages: int, fallback: int}, email: array{messages: int, fallback: int}}
     */
    public function pending(string $date = '', ?string $vetId = null): array
    {
        $window = self::windows($date);
        $day = $window['date'];
        $rows = $this->dueFrom($day, $vetId);
        $counts = [];
        foreach (array_keys(NotifyRepository::CHANNELS) as $channel) {
            $alone = count(array_filter($rows, fn (object $r) => $this->through($r, $channel, false) !== null));
            $both = count(array_filter($rows, fn (object $r) => $this->through($r, $channel, true) !== null));
            // What the other channel adds, so ticking the box adds it to the number shown.
            $counts[$channel] = ['messages' => $alone, 'fallback' => $both - $alone];
        }

        return ['date' => $day, 'appointments_until' => $window['appointments'],
            'until' => $window['notifications'], 'appointment_days' => self::APPOINTMENT_DAYS, ...$counts];
    }

    /**
     * The two windows a day's sending reaches over: the last day of the
     * appointments it writes about, and the last day of the reminders.
     *
     * Public, and static because it is arithmetic on a date and nothing else:
     * **the dashboard's list of appointments is drawn over exactly these
     * days** [305]. «Tell the owners» is the action over that list, and a
     * button may promise only what is under it — so what it says it will send
     * and what the clinic can see are one window read twice, and a day added
     * to `APPOINTMENT_DAYS` moves the sending and the list together. $date is
     * read as pending() reads it (self::day), so an empty or impossible day is
     * today for the list exactly as it is for the buttons.
     *
     * The reminders' end is the **same** week [307]: the days the dashboard's
     * Notifications list shows, counted from the one constant that says how
     * far that list reads (`REMINDER_DAYS_AHEAD`), so an owner is written to
     * about every reminder the clinic can see and the two cannot part again.
     *
     * @return array{date: string, appointments: string, notifications: string}
     */
    public static function windows(string $date = ''): array
    {
        $day = self::day($date);

        return ['date' => $day, 'appointments' => self::until($day, self::APPOINTMENT_DAYS),
            'notifications' => CarbonImmutable::parse($day)->addDays(self::REMINDER_DAYS_AHEAD)->format('Y-m-d')];
    }

    /**
     * Tell every owner who hasn't been told yet: about the appointments of
     * $date and the day after it, and about the reminders due from that day
     * to a week later — through $channel, and through the other one for
     * the owners $channel can't reach, when $fallback is on.
     *
     * Each message is paid for and marked on its own, exactly as a single one
     * is (send()), so what has gone out stands whatever happens to the rest:
     * when the SMS run out the remaining ones are simply left unsent — and
     * said so — rather than the whole thing failing.
     *
     * @return array{sms: int, email: int, unpaid: int, failed: array{sms: int, email: int}, date: string, sms_left: int|null}
     *
     * @throws RecordException 422 for anything that is not one of our channels
     */
    public function sendAll(User $user, string $channel, mixed $date, mixed $fallback, ?string $vetId = null): array
    {
        if (! isset(NotifyRepository::CHANNELS[$channel])) {
            throw new RecordException([__('Nothing to send: this is not an appointment or a reminder we know.')]);
        }
        $day = self::day(is_string($date) ? $date : '');
        $orTheOther = filter_var($fallback, FILTER_VALIDATE_BOOL);
        $at = now()->format('Y-m-d H:i:s');
        $sent = ['sms' => 0, 'email' => 0];
        $unpaid = 0;
        $failed = ['sms' => 0, 'email' => 0];
        foreach ($this->dueFrom($day, $vetId) as $row) {
            $by = $this->through($row, $channel, $orTheOther);
            if ($by === null) {
                continue;
            }
            // Every SMS is counted before it is marked, one at a time in the row's
            // own numbers: the ones there is nothing left to pay for are not sent,
            // not marked, and not silently forgotten either.
            if ($by === 'sms' && ! $this->sms->spend($user->id)) {
                $unpaid++;

                continue;
            }
            // And every message is handed over before it is marked, for the same
            // reason: one the provider or the mail server wouldn't take is counted
            // as not sent — given back, where it was paid for — and the owners
            // after it are still written to.
            if ($by === 'sms' && ! $this->text($user, $row->about, $row)) {
                $this->sms->giveBack($user->id);
                $failed['sms']++;

                continue;
            }
            if ($by === 'email' && ! $this->deliver($user, $row->about, $row)) {
                $failed['email']++;

                continue;
            }
            $this->rows->stamp($row->about, (string) $row->id, $by, $at);
            $sent[$by]++;
        }

        // One line for the whole day's sending [342], however many went.
        if ($sent['sms'] + $sent['email'] > 0) {
            Acted::dispatch('told_all', detail: trim(($sent['sms'] ? 'SMS '.$sent['sms'] : '')
                .($sent['sms'] && $sent['email'] ? ' · ' : '').($sent['email'] ? 'Email '.$sent['email'] : '')));
        }

        return [...$sent, 'unpaid' => $unpaid, 'failed' => $failed, 'date' => $day,
            'sms_left' => $sent['sms'] || $unpaid ? $this->sms->settings($user)['left'] : null];
    }

    /**
     * Which channel a thing would actually go out by: $channel where it can
     * reach the owner, the other one where it can't and $fallback allows it,
     * and nothing at all where the owner has already been told that way or
     * where neither can reach them any more (App\Support\Notifiable — the
     * same rules a single message is held to).
     */
    private function through(object $row, string $channel, bool $fallback): ?string
    {
        $other = $channel === 'sms' ? 'email' : 'sms';
        $wants = Notifiable::wants($row->owner_notify ?? null);
        $can = fn (string $by) => Notifiable::can($by, $row->due_at, $row->owner_email, $row->owner_confirmed_email, $row->owner_phone, $wants);
        $told = fn (string $by) => $row->{NotifyRepository::CHANNELS[$by]} !== null;

        if ($can($channel)) {
            return $told($channel) ? null : $channel;
        }

        return $fallback && $can($other) && ! $told($other) ? $other : null;
    }

    /**
     * Everything a day's sending looks at: the appointments of that day and
     * the next — the hours of it already gone fall away on their own
     * (Notifiable) — and the occurrences due from it to a week later. Each
     * row carries what it is about, so it can be marked once it has gone.
     *
     * @return array<int, object>
     */
    private function dueFrom(string $day, ?string $vetId = null): array
    {
        $rows = [];
        $ends = self::windows($day);
        $windows = [
            ['appointment', "$day 00:00:00", $ends['appointments'].' 23:59:59'],
            ['notification', $day, $ends['notifications']],
        ];
        foreach ($windows as [$about, $from, $to]) {
            foreach ($this->rows->due($about, $from, $to, $vetId) as $row) {
                $row->about = $about;
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** The last day a window of $days reaches, counting $day as the first of them. */
    private static function until(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days - 1)->format('Y-m-d');
    }

    /** The day asked for, or today when it is missing or not a date — as the dashboard reads it. */
    private static function day(string $date): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day && $day->format('Y-m-d') === $date ? $date : CarbonImmutable::today()->format('Y-m-d');
    }
}
