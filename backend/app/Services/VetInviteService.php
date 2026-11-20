<?php

namespace App\Services;

use App\Events\Acted;
use App\Exceptions\RecordException;
use App\Mail\VetInvitation;
use App\Models\User;
use App\Repositories\VetInviteRepository;
use App\Support\CalendarInvite;
use App\Support\Notifiable;
use App\Support\OutgoingMail;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sending an appointment to its vet as a calendar invitation, from the
 * calendar's card, the appointment's own and the question before a change:
 * an email to the address on the vet's card with an `.ics` the vet's calendar
 * takes in.
 *
 * Sending again is allowed on purpose, as it is for the owner: the event
 * keeps one UID per appointment, so a second invitation after the hour has
 * moved **moves** the event in the vet's calendar instead of adding another.
 *
 * **Withdrawing** (`METHOD:CANCEL`) takes it off again — when the appointment
 * is cancelled, deleted, or given to another vet. It goes to whoever the
 * invitation was sent to (`vet_invited_to`, `vet_invited_name`), copied as it
 * went, because after a change of vet that is no longer the vet on it.
 *
 * Only an appointment still ahead: the vet's calendar has no use for one that
 * has gone, and the owner's messages hold to the same rule.
 */
class VetInviteService
{
    /** As NotifyService refuses an id: longer than any code is no code. */
    private const MAX_ID = 30;

    public function __construct(private VetInviteRepository $rows) {}

    /**
     * What the appointment's card and the question before a change draw from:
     * the vet, whether they can be reached, whether it may be sent, when it
     * last went and to whom. With $otherVet, the same of the vet the
     * appointment is about to be given to (`other`). Null for an appointment
     * this clinic hasn't got.
     *
     * @return array<string, mixed>|null
     */
    public function state(string $id, ?string $otherVet = null): ?array
    {
        $row = mb_strlen($id) > self::MAX_ID ? null : $this->rows->find($id);
        if ($row === null) {
            return null;
        }
        $state = self::stateOf($row);
        if ($otherVet !== null && $otherVet !== '' && mb_strlen($otherVet) <= self::MAX_ID) {
            $vet = $this->rows->vet($otherVet);
            $state['other'] = $vet === null ? null : ['vet' => $vet->name, 'reach' => Notifiable::hasEmail($vet->email)];
        }

        return $state;
    }

    /**
     * The same answers for any row carrying the appointment's start, status,
     * stamp and the vet's name and address — the calendar's week as well as
     * the card.
     *
     * @return array{vet: ?string, reach: bool, can: bool, cancel: bool, invited_at: ?string, invited_vet: ?string, same: bool, withdraw: bool}
     */
    public static function stateOf(object $row): array
    {
        $reach = Notifiable::hasEmail($row->vet_email ?? null);
        $invited = ($row->vet_invited_at ?? null) !== null;
        $to = self::invitedTo($row);

        return [
            'vet' => $row->vet ?? null,
            'reach' => $reach,
            'can' => $reach && self::why($row) === null,
            'cancel' => ($row->status ?? '') === 'cancelled',
            'invited_at' => self::minute($row->vet_invited_at ?? null),
            // Who has the event, and whether that is still the vet on it.
            'invited_vet' => $invited ? ($row->vet_invited_name ?? $row->vet ?? null) : null,
            'same' => $invited && $to !== '' && mb_strtolower($to) === mb_strtolower(trim((string) ($row->vet_email ?? ''))),
            // Whether a cancellation could reach them now.
            'withdraw' => $invited && Notifiable::hasEmail($to) && ! Notifiable::hasPassed((string) ($row->start_time ?? '')),
        ];
    }

    /**
     * Send the appointment to its vet — or, cancelled, withdraw it from the
     * vet who has it.
     *
     * `$renew` [422]: where this same vet has it already, the cancellation of
     * the event goes first and the updated invitation after it — what the
     * clinic asks for when it wants the old event gone rather than moved. The
     * invitation carries the higher sequence, so a calendar reads the two in
     * that order even when both go in the same second.
     *
     * @return array{id: string, invited_at: ?string, cancel: bool, email: string, renewed: bool}
     */
    public function send(User $user, mixed $id, bool $renew = false): array
    {
        [$key, $row] = $this->read($id);
        if ($row->status === 'cancelled') {
            return [...$this->withdraw($user, $key), 'renewed' => false];
        }
        if (($row->veterinarian_id ?? null) === null) {
            throw new RecordException([__('This appointment has no vet.')]);
        }
        if (! Notifiable::hasEmail($row->vet_email)) {
            throw new RecordException([__('This vet has no email on their card, so no invitation can be sent.')]);
        }
        if (($why = self::why($row)) !== null) {
            throw new RecordException([$why]);
        }
        // Sent before to this same vet: an update of the event they have, and says so.
        $updated = self::stateOf($row)['same'];
        $to = trim((string) $row->vet_email);
        $renewed = $renew && $updated;
        $sequence = now()->getTimestamp();

        if ($renewed && ! $this->deliver($user, self::addressedTo($row, self::invitedTo($row)), true, false, $sequence)) {
            throw new RecordException([__('The email could not be sent. Please try again.')]);
        }
        if (! $this->deliver($user, $row, false, $updated, $renewed ? $sequence + 1 : null)) {
            throw new RecordException([__('The email could not be sent. Please try again.')]);
        }
        $at = now()->format('Y-m-d H:i:s');
        $this->rows->stamp($key, $at, $to, (string) ($row->vet ?? ''));
        // Into the clinic's activity log [342]: who sent which appointment to which vet.
        Acted::dispatch('vet_invited', 'appointments', $key, self::name($row), $row->vet);

        return ['id' => $key, 'invited_at' => substr($at, 0, 16), 'cancel' => false, 'email' => $to, 'renewed' => $renewed];
    }

    /**
     * Take the appointment off the calendar of the vet it was sent to — the
     * one it was sent to, not necessarily the one on it now. The stamp goes:
     * nobody has it any more.
     *
     * @return array{id: string, invited_at: null, cancel: true, email: string}
     */
    public function withdraw(User $user, mixed $id): array
    {
        [$key, $row] = $this->read($id);
        $to = $this->toWithdraw($row);
        if (! $this->deliver($user, self::addressedTo($row, $to), true, false)) {
            throw new RecordException([__('The email could not be sent. Please try again.')]);
        }
        $this->rows->clear($key);
        Acted::dispatch('vet_cancelled', 'appointments', $key, self::name($row), $row->vet_invited_name ?? $row->vet);

        return ['id' => $key, 'invited_at' => null, 'cancel' => true, 'email' => $to];
    }

    /**
     * An appointment about to be deleted, read while it is still there: what a
     * cancellation after the delete needs. Null where there is nobody to tell.
     */
    public function before(string $id): ?object
    {
        $row = mb_strlen($id) > self::MAX_ID ? null : $this->rows->find($id);

        return $row !== null && self::stateOf($row)['withdraw'] ? $row : null;
    }

    /**
     * The cancellation of an appointment that has just been deleted — sent
     * only once the delete has gone through, so nobody is told about a delete
     * that was refused. True when it went, false when it did not, null when
     * there was nobody to tell.
     */
    public function deleted(User $user, ?object $row): ?bool
    {
        if ($row === null) {
            return null;
        }
        $to = self::invitedTo($row);
        if (! $this->deliver($user, self::addressedTo($row, $to), true, false)) {
            return false;
        }
        Acted::dispatch('vet_cancelled', null, null, self::name($row), $row->vet_invited_name ?? $row->vet);

        return true;
    }

    /** @return array{0: string, 1: object} */
    private function read(mixed $id): array
    {
        $key = is_string($id) ? trim($id) : '';
        if ($key === '' || mb_strlen($key) > self::MAX_ID) {
            throw RecordException::notFound();
        }

        return [$key, $this->rows->find($key) ?? throw RecordException::notFound()];
    }

    /** Who a cancellation goes to, or why there is none. */
    private function toWithdraw(object $row): string
    {
        if (($row->vet_invited_at ?? null) === null) {
            throw new RecordException([__('The vet was never sent this appointment, so there is nothing to call off.')]);
        }
        if (Notifiable::hasPassed((string) $row->start_time)) {
            throw new RecordException([__('That has already passed: nothing is sent about it now.')]);
        }
        $to = self::invitedTo($row);
        if (! Notifiable::hasEmail($to)) {
            throw new RecordException([__('This vet has no email on their card, so no invitation can be sent.')]);
        }

        return $to;
    }

    /** The address it was sent to — the vet's own where it was sent before that was kept. */
    private static function invitedTo(object $row): string
    {
        return trim((string) ($row->vet_invited_to ?? $row->vet_email ?? ''));
    }

    /** The row addressed to the vet who has the event, by the name it was sent under. */
    private static function addressedTo(object $row, string $to): object
    {
        $copy = clone $row;
        $copy->vet_email = $to;
        $copy->vet = $row->vet_invited_name ?? $row->vet;

        return $copy;
    }

    /** How the activity log names it: the pet and the hour. */
    private static function name(object $row): string
    {
        return trim(($row->patient ?? $row->patient_name ?? '').' · '.substr((string) $row->start_time, 0, 16), ' ·');
    }

    /**
     * Why this appointment can't be sent, in the words the refusal uses; null
     * when it can. The vet's address is asked apart — `reach` — so a card can
     * leave the button out rather than grey it.
     */
    private static function why(object $row): ?string
    {
        if (Notifiable::hasPassed((string) ($row->start_time ?? ''))) {
            return __('That has already passed: nothing is sent about it now.');
        }
        $status = $row->status ?? '';
        if ($status === 'cancelled') {
            // Off before the vet ever had it: there is no event of theirs to take away.
            return ($row->vet_invited_at ?? null) === null
                ? __('The vet was never sent this appointment, so there is nothing to call off.')
                : null;
        }

        return $status === 'scheduled' ? null : __('Only a scheduled appointment can be sent to the vet.');
    }

    private function deliver(User $user, object $row, bool $cancel, bool $updated, ?int $sequence = null): bool
    {
        // By the practice's own name [330]: the vet knows the clinic, not the account.
        $clinic = $user->clinicName();
        // Each by the name the appointment kept where the record has gone.
        $row->patient ??= $row->patient_name ?? null;
        $row->room ??= $row->room_name ?? null;
        $start = (string) $row->start_time;
        // An appointment with no end is the calendar's assumed length, in the
        // event and in the message alike.
        $row->end_time ??= CarbonImmutable::parse($start)->addMinutes(AppointmentService::ASSUMED_MINUTES)->format('Y-m-d H:i:s');
        $row->address = trim((string) ($user->clinicRow()->letterhead()['address'] ?? ''));
        $where = implode(', ', array_filter([$clinic, $row->address, (string) ($row->room ?? '')], fn (string $part) => $part !== ''));

        try {
            $locale = OutgoingMail::language($user->locale);
            $ics = $this->ics($row, $clinic, $start, (string) $row->end_time, $where, $cancel, $locale, $sequence);
            Mail::to(trim((string) $row->vet_email))
                ->locale($locale)
                ->send(new VetInvitation($row, $clinic, $ics, $cancel, (string) $user->email, $updated));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The event itself, its words in the clinic's language like the message
     * around it. The UID is the clinic and the appointment's code — codes
     * repeat between clinics — so it is the same event every time it is sent.
     */
    private function ics(object $row, string $clinic, string $start, string $end, string $where, bool $cancel, string $locale,
        ?int $sequence = null): string
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            $reason = trim((string) ($row->reason ?? ''));
            $summary = trim(($row->patient ?? '').($reason !== '' ? ' — '.$reason : ''));
            // The appointment in full, as the message lists it: the event is
            // what the vet opens later, the email long gone.
            $description = implode("\n", VetInvitation::details($row, $clinic));
        } finally {
            app()->setLocale($previous);
        }
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'vetpal.net';

        return CalendarInvite::write([
            'uid' => 'appointment-'.Tenant::id().'-'.$row->appointment_id.'@'.$host,
            'method' => $cancel ? 'CANCEL' : 'REQUEST',
            'start' => $start,
            'end' => $end,
            'summary' => $summary === '' ? $clinic : $summary,
            'description' => $description,
            'location' => $where,
            'organizer' => [$clinic, (string) config('mail.from.address')],
            // The mailbox it really reaches [425]: while email goes to the test
            // address (App\Services\DeliveryService), that address is who reads
            // it, and a calendar only lets an update or a cancellation change the
            // event of someone the event names. Naming the vet there left the
            // tester with a copy of their own that no cancellation could reach.
            'attendee' => [(string) ($row->vet ?? ''), app(DeliveryService::class)->redirect('email') ?? trim((string) $row->vet_email)],
            ...($sequence === null ? [] : ['sequence' => $sequence]),
        ]);
    }

    private static function minute(mixed $at): ?string
    {
        return is_string($at) && $at !== '' ? substr($at, 0, 16) : null;
    }
}
