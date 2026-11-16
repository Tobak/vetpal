<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Mail\AppointmentRequested;
use App\Repositories\AppointmentRequestRepository;
use App\Repositories\OwnerEmailRepository;
use App\Repositories\PortalRepository;
use App\Repositories\RecordRepository;
use App\Support\OutgoingMail;
use App\Support\PortalNews;
use App\Support\PortalOwner;
use App\Support\Registry;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * An animal's owner asking their clinic for an appointment, from the portal —
 * and the clinic answering.
 *
 * **A request carries a day and a part of the day, and no hour.** That is not
 * a simplification, it is the only honest thing the app can offer: the clinic
 * hours are one constant for every practice (the Registry's
 * appointments.start_time 'hours'), and there are no opening days, no
 * holidays, no vet schedules and no stored appointment length to work a free
 * slot out of — a room booked twice over is not even refused, only warned
 * about. A grid of free hours would therefore be a guess shown as a fact, and
 * the only truthful version of it would show a client exactly when the
 * practice is empty. So the owner says which day would suit and whether the
 * morning or the evening is better, and the clinic books the hour.
 *
 * It is also what the thing **is**. The portal reads a clinic's records and
 * writes none of them; a request is not a record of anything the clinic did,
 * it is an ask the clinic is free to decline, and it is never an appointment
 * until the clinic has made one of it. Nothing here puts a row on a calendar.
 *
 * What is **not** said back to the owner is as deliberate as what is: no hour
 * is offered, nothing says whether the clinic is busy that day, and the
 * clinic's own note on a request is never shown. An owner learns an hour the
 * one way they always have — the appointment itself appears, and
 * App\Services\NotifyService tells them about it.
 */
class AppointmentRequestService
{
    /**
     * The parts of a day an owner can ask for, as the hours they mean. Worked
     * out from the Registry's own clinic hours rather than written twice, so
     * the words in the portal and the times the calendar offers cannot drift
     * apart — the day is split in three equal pieces of its 08:00–20:00.
     *
     * @return array<string, array{int, int}>
     */
    public static function parts(): array
    {
        [$open, $close] = Registry::get('appointments')['fields']['start_time']['hours'];
        $third = intdiv($close - $open, 3);

        return [
            'morning' => [$open, $open + $third],
            'midday' => [$open + $third, $open + 2 * $third],
            'evening' => [$open + 2 * $third, $close],
            'any' => [$open, $close],
        ];
    }

    /**
     * How many asks one owner may have waiting at one practice. Not a rule
     * about politeness: without it the portal is a way for anybody with an
     * address a clinic lists to fill that clinic's queue.
     */
    public const MAX_PENDING = 5;

    /** How far ahead a day may be asked for. Further off than this is not a plan. */
    public const HORIZON_DAYS = 180;

    /** As long a reason as the column holds, and as much as a clinic will read. */
    public const MAX_REASON = 255;

    /** How many of their own requests the portal hands over, per page. */
    public const ROWS = 50;

    /** How many waiting requests the clinic's dashboard shows. */
    public const QUEUE = 10;

    public function __construct(
        private AppointmentRequestRepository $requests,
        private PortalRepository $portal,
        private RecordRepository $records,
        private OwnerEmailRepository $clinics,
        private PortalPushService $push,
    ) {}

    /* ------------------------------------------------------- the owner's side */

    /**
     * The owner asking. Everything is checked against who they were worked
     * out to be and never against what the request body says: the clinic
     * comes from the (clinic, owner) pair, and the pet has to be one of that
     * pair's — anything else is a 404, like every other code that is not
     * theirs.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the request as the portal reads it
     *
     * @throws RecordException 404 not their pet, 422 a day that has gone, too far off, or too many waiting
     */
    public function make(PortalOwner $who, int $clinicId, string $patientId, array $input): array
    {
        $at = $who->at($clinicId);
        $pet = $this->portal->pet($at, $clinicId, $patientId) ?? throw RecordException::notFound();

        $preferred = $this->day($input['preferred_date'] ?? null, __('Choose a day that would suit you.'));
        $second = ($input['second_date'] ?? '') === '' || $input['second_date'] === null
            ? null : $this->day($input['second_date'], __('That second day cannot be read.'));
        if ($second !== null && $second->lessThanOrEqualTo($preferred)) {
            throw new RecordException([__('The second choice has to be a different, later day.')]);
        }
        $part = $this->oneOf($input['part_of_day'] ?? 'any', 'part_of_day');
        $urgency = $this->oneOf($input['urgency'] ?? 'whenever', 'urgency');
        $reason = $this->reason($input['reason'] ?? '');

        if ($this->requests->countPending($at) >= self::MAX_PENDING) {
            throw new RecordException([__('You already have :count requests waiting at this clinic. Please wait for an answer before asking again.',
                ['count' => self::MAX_PENDING])]);
        }

        // Written as the clinic's own row, through the generic insert, so it is
        // numbered (X001) and keyed exactly as one the clinic typed — the portal
        // is in no tenant of its own, which is what Tenant::act is for.
        $id = Tenant::act($clinicId, fn () => $this->records->insertWithNewId('appointment_requests', [
            'patient_id' => $patientId,
            'preferred_date' => $preferred->format('Y-m-d'),
            'second_date' => $second?->format('Y-m-d'),
            'part_of_day' => $part,
            'urgency' => $urgency,
            'reason' => $reason === '' ? null : $reason,
            'status' => 'pending',
            'requested_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
        ]));

        $this->tellTheClinic($clinicId, (string) $pet->name, $preferred, $second, $part, $urgency, $reason);

        $row = $this->requests->findForOwner($at, $id) ?? throw RecordException::notFound();

        return $this->row($row);
    }

    /**
     * Their own requests, for the portal's pages — every clinic's, or one
     * pet's.
     *
     * @return array<int, array<string, mixed>>
     */
    public function theirs(PortalOwner $who, ?string $patientId = null): array
    {
        return array_map(fn (object $row) => $this->row($row),
            $this->requests->forOwner($who, $patientId, self::ROWS));
    }

    /**
     * The owner taking one back. Being theirs is proved by the narrowed read
     * first; the UPDATE is then conditional on it still being pending, so a
     * second press changes nothing and is told so plainly rather than
     * pretending.
     *
     * @throws RecordException 404 not theirs, 409 already answered
     */
    public function withdraw(PortalOwner $who, int $clinicId, string $id): void
    {
        $at = $who->at($clinicId);
        $row = $this->requests->findForOwner($at, $id) ?? throw RecordException::notFound();
        if ((string) $row->status !== 'pending') {
            throw new RecordException([__('The clinic has already answered this request.')], 409);
        }
        if (! $this->requests->withdraw($clinicId, $id, CarbonImmutable::now()->format('Y-m-d H:i:s'))) {
            throw new RecordException([__('The clinic has already answered this request.')], 409);
        }
    }

    /* ------------------------------------------------------ the clinic's side */

    /**
     * What the clinic has not answered, for the dashboard: soonest day first,
     * with the pet and whose it is, since a request is read by its name and
     * never by its code.
     *
     * @return array{count: int, rows: array<int, array<string, mixed>>}
     */
    public function queue(): array
    {
        $rows = $this->requests->pending(self::QUEUE);

        return [
            'count' => $this->requests->pendingCount(),
            'rows' => array_map(fn (object $row) => $this->row($row) + [
                'owner' => $row->owner === null ? null : (string) $row->owner,
                'owner_phone' => $row->owner_phone === null ? null : (string) $row->owner_phone,
            ], $rows),
        ];
    }

    /**
     * How many the clinic has not answered, and nothing else — the number on
     * the navbar's own badge.
     *
     * Apart from queue() on purpose: that one is a page's worth of rows with
     * the pet and the owner joined on, and this is asked by **every** page the
     * clinic has open, on a slow timer. It is one indexed COUNT over
     * (user_id, status, preferred_date), which is what makes asking it that
     * often honest.
     */
    public function waiting(): int
    {
        return $this->requests->pendingCount();
    }

    /**
     * How one appointment stands with the owners' asks — what an appointment's
     * own card draws (`shared/request-card.ts`).
     *
     * Two halves, and a card is worth drawing when either is there:
     *   `answered` — the ask this appointment was booked as, where it was.
     *     Read **backwards** from the appointment, because the link lives on
     *     the request and nowhere else; an appointment carries no column of
     *     its own, so there is no second copy to disagree with it.
     *   `open` — this animal's asks still waiting, which the clinic may
     *     connect this appointment to. Its own pet's alone: an ask is about
     *     one animal, and an appointment for another could not answer it.
     *
     * Null where there is nothing to say at all — an appointment of another
     * clinic's, or one whose pet is gone and which answered nothing. That is
     * the card's cue to draw no part, as the «Tell the owner» one does.
     *
     * @return array{answered: array<string, mixed>|null, open: list<array<string, mixed>>}|null
     */
    public function stateFor(string $appointmentId): ?array
    {
        $appointment = $this->records->find('appointments', $appointmentId);
        if ($appointment === null) {
            return null;
        }
        $answered = $this->requests->bookedAs($appointmentId);
        // A cancelled or finished appointment is not something to answer a new
        // ask with — the clinic would be telling an owner their request was
        // booked as an hour that is off — so nothing is offered for one. What
        // it already answered is still shown: that is history, and true.
        $open = ($appointment['status'] ?? '') === 'scheduled'
            ? $this->requests->pendingForPatient((string) ($appointment['patient_id'] ?? ''), self::QUEUE)
            : [];
        if ($answered === null && $open === []) {
            return null;
        }

        return [
            'answered' => $answered === null ? null : $this->row($answered),
            'open' => array_map(fn (object $row) => $this->row($row), $open),
        ];
    }

    /**
     * The clinic answering one: 'booked' with the appointment it became, or
     * 'declined'. Conditional on it still being pending, so two people
     * pressing at once answer it once.
     *
     * @return array<string, mixed> the request as it now stands
     *
     * @throws RecordException 404 unknown, 422 an appointment that is not this clinic's, 409 already answered
     */
    public function answer(string $id, string $status, ?string $appointmentId = null): array
    {
        if (! in_array($status, ['booked', 'declined'], true)) {
            throw new RecordException([__('A request is either booked or declined.')]);
        }
        $row = $this->requests->find($id) ?? throw RecordException::notFound();
        if ($status === 'booked') {
            if ($appointmentId === null || $appointmentId === '') {
                throw new RecordException([__('Say which appointment the request was booked as.')]);
            }
            // The clinic's own, or nothing: Tenant is what makes that true.
            $appointment = $this->records->find('appointments', $appointmentId)
                ?? throw new RecordException([__('That appointment could not be found.')]);
            // And **this animal's**. An ask is about one pet, so an appointment
            // for another cannot be the answer to it — the owner would be told
            // their request was booked and find an hour for somebody else's
            // animal. Both sides have to still have a pet for the question to
            // mean anything: a request that kept only a deleted pet's name is
            // not matchable, and is not offered to be connected either
            // (App\Repositories\AppointmentRequestRepository::pendingForPatient).
            if (($row->patient_id ?? null) === null
                || (string) $appointment['patient_id'] !== (string) $row->patient_id) {
                throw new RecordException([__('That appointment is for another animal, so it cannot answer this request.')]);
            }
        } else {
            $appointmentId = null;
        }
        $when = CarbonImmutable::now()->format('Y-m-d H:i:s');
        if (! $this->requests->answer($id, $status, $appointmentId, $when)) {
            throw new RecordException([__('This request has already been answered.')], 409);
        }
        // The three columns the UPDATE just wrote, on the row already read:
        // reading it back would be a second query for an answer we have.
        $row->status = $status;
        $row->appointment_id = $appointmentId;
        $row->answered_at = $when;
        // A decline is the one answer nothing else would ever tell them: a
        // request **booked** is said by the appointment the clinic made first,
        // which carries the hour this answer has not got
        // (App\Listeners\PushToOwner). The conditional UPDATE above is what
        // makes it exactly once however many times the button is pressed.
        if ($status === 'declined') {
            $this->push->aboutPet((string) ($row->patient_id ?? ''), PortalNews::DECLINED,
                (string) $row->preferred_date, 'appointment_requests:'.$id);
        }

        return $this->row($row);
    }

    /* ----------------------------------------------------------------- inside */

    /**
     * A request as both sides read it. The pet is named, never coded, and the
     * name a request **kept** of a deleted pet stands in for it (the Registry's
     * 'keeps_name'), so an ask outlives the animal it was about.
     *
     * The clinic's own `note` is deliberately not here: one shape serves both
     * readers, so anything in it is something the owner may see.
     *
     * @return array<string, mixed>
     */
    private function row(object $row): array
    {
        return [
            'clinic_id' => (int) $row->user_id,
            'id' => (string) $row->request_id,
            'patient_id' => $row->patient_id === null ? null : (string) $row->patient_id,
            'patient' => (string) ($row->patient ?? $row->patient_name ?? ''),
            'preferred_date' => (string) $row->preferred_date,
            'second_date' => $row->second_date === null ? null : (string) $row->second_date,
            'part_of_day' => (string) $row->part_of_day,
            'urgency' => (string) $row->urgency,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'status' => (string) $row->status,
            'appointment_id' => $row->appointment_id === null ? null : (string) $row->appointment_id,
            'requested_at' => $row->requested_at === null ? null : (string) $row->requested_at,
            'answered_at' => $row->answered_at === null ? null : (string) $row->answered_at,
        ];
    }

    /** A day, today or later and not past the horizon. */
    private function day(mixed $raw, string $missing): CarbonImmutable
    {
        $text = is_scalar($raw) ? trim((string) $raw) : '';
        if ($text === '') {
            throw new RecordException([$missing]);
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $text);
        if (! $day || $day->format('Y-m-d') !== $text) {
            throw new RecordException([$missing]);
        }
        $today = CarbonImmutable::now()->startOfDay();
        if ($day->lessThan($today)) {
            throw new RecordException([__('That day has gone. Choose today or a day after it.')]);
        }
        if ($day->greaterThan($today->addDays(self::HORIZON_DAYS))) {
            throw new RecordException([__('Choose a day within the next :count months.',
                ['count' => intdiv(self::HORIZON_DAYS, 30)])]);
        }

        return $day;
    }

    /** One of the options the Registry itself lists for that field, and nothing else. */
    private function oneOf(mixed $raw, string $field): string
    {
        $meta = Registry::get('appointment_requests')['fields'][$field];
        $value = is_scalar($raw) ? (string) $raw : '';

        return array_key_exists($value, $meta['options']) ? $value : (string) $meta['default'];
    }

    /** What it is about, in the owner's words: cut rather than refused. */
    private function reason(mixed $raw): string
    {
        $text = is_scalar($raw) ? (string) $raw : '';
        // Control characters out, newlines included: a reason is one line.
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '');

        return mb_substr(trim(preg_replace('/ {2,}/u', ' ', $text) ?? ''), 0, self::MAX_REASON);
    }

    /**
     * Telling the practice one has come in, by email to its own address.
     *
     * Best effort, and deliberately so: the owner pressed a button and their
     * ask is already written, so a mail server that is down must not lose it
     * or answer them with an error about something they cannot act on. That is
     * the opposite of App\Services\OwnerMessageService, where the message
     * **is** the whole act and a refusal has to be said — here the dashboard
     * is the reliable half and the email only the fast one.
     */
    private function tellTheClinic(int $clinicId, string $pet, CarbonImmutable $preferred, ?CarbonImmutable $second,
        string $part, string $urgency, string $reason): void
    {
        try {
            $clinic = $this->clinics->clinic($clinicId);
            $address = is_string($clinic->email ?? null) ? (string) $clinic->email : '';
            if ($address === '') {
                return;
            }
            Mail::to($address)
                ->locale(OutgoingMail::language($clinic->locale ?? null))
                ->send(new AppointmentRequested(
                    clinic: (string) ($clinic->name ?? config('app.name')),
                    address: $address,
                    pet: $pet,
                    preferred: $preferred->format('Y-m-d'),
                    second: $second?->format('Y-m-d'),
                    partOfDay: $part,
                    urgency: $urgency,
                    reason: $reason,
                ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
