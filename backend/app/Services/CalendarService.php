<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\Appointment;
use App\Repositories\AppointmentRepository;
use App\Repositories\HospitalizationRepository;
use App\Support\Notifiable;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * The calendar's week, in both of the shapes the page can show it: the
 * appointments in their hours, and the **ward** — who was in the clinic on
 * each of its days — with moving an appointment on the first of the two.
 */
class CalendarService
{
    /** Most stays one week of the ward draws: a cage list, not a diary. */
    private const WARD_LIMIT = 100;

    public function __construct(private AppointmentRepository $appointments, private RecordService $records,
        private HospitalizationRepository $ward) {}

    /**
     * Appointments of the week (Monday–Sunday) containing $date (Y-m-d); the
     * current week if the date is missing or invalid. Optionally one vet's
     * only, or one room's.
     *
     * @return array{monday: string, date: string, appointments: array}
     */
    public function week(string $date, ?string $vetId, ?string $roomId = null): array
    {
        [$d, $monday] = $this->weekOf($date);

        $appointments = $this->appointments->between($monday, $monday->modify('+7 days'), $vetId ?: null, $roomId ?: null)
            ->map(fn (Appointment $a) => [
                'id' => $a->appointment_id,
                'start_time' => $a->start_time->format('Y-m-d H:i:s'),
                'end_time' => $a->end_time?->format('Y-m-d H:i:s'),
                'status' => $a->status,
                'reason' => $a->reason,
                // Each by name — and by the name the appointment **kept** where the
                // record itself has been deleted (the Registry's 'keeps_name'): a pet,
                // a vet or a room tidied away leaves the day it was booked on standing
                // and still readable. `patient_id` says which of the two it is: a name
                // with no code behind it has no card to open.
                'patient_id' => $a->patient?->patient_id,
                'patient' => $a->patient->name ?? $a->patient_name,
                'vet' => $a->veterinarian->name ?? $a->veterinarian_name,
                // The room by name, which a card shows only where the clinic has
                // more than one.
                'room' => $a->room->name ?? $a->room_name,
                // Whether the owner can be told at all, and whether each channel reaches
                // them at all: not about a time that has gone, not without an email or a
                // mobile number, not at an address the owner hasn't confirmed, and not
                // to an owner who has said no to these messages.
                ...Notifiable::state($a->start_time->format('Y-m-d H:i:s'), $a->patient?->owner?->email,
                    $a->patient?->owner?->email_confirmed_as, $a->patient?->owner?->phone,
                    Notifiable::wants($a->patient?->owner?->notify)),
                // When the owner was told about it, per channel (null: not yet).
                'sms_sent_at' => $a->sms_sent_at?->format('Y-m-d H:i'),
                'email_sent_at' => $a->email_sent_at?->format('Y-m-d H:i'),
                // Sending it to its vet as a calendar invitation: whether the vet has an
                // address at all, whether it may be sent now, and when it last went.
                ...self::invite(VetInviteService::stateOf((object) [
                    'start_time' => $a->start_time->format('Y-m-d H:i:s'), 'status' => $a->status,
                    'vet' => $a->veterinarian?->name, 'vet_email' => $a->veterinarian?->email,
                    'vet_invited_at' => $a->vet_invited_at?->format('Y-m-d H:i'),
                ])),
            ])->all();

        return ['monday' => $monday->format('Y-m-d'), 'date' => $d->format('Y-m-d'), 'appointments' => $appointments];
    }

    /**
     * The other week the same page draws: the **ward** of the week containing
     * $date — every stay that was in the building at any moment of it, the
     * longest one first.
     *
     * It is here and not in App\Services\HospitalizationService because of the
     * one line above it: which Monday a date belongs to is the calendar's own
     * rule, and the two tabs of one page must not be able to disagree about
     * what week they are showing.
     *
     * **Neither the vet nor the room narrows it**, and the tab hides both
     * dropdowns while it is open: a room is where an appointment is held and
     * has nothing to do with a cage, and an animal in a cage is the practice's
     * charge all day whoever admitted it — the same rule the dashboard's board
     * follows (App\Services\HospitalizationService::board).
     *
     * @return array{monday: string, date: string, stays: array<int, array<string, string|null>>}
     */
    public function ward(string $date): array
    {
        [$d, $monday] = $this->weekOf($date);
        $to = $monday->modify('+7 days');
        $stays = array_map(fn (object $s) => [
            'id' => (string) $s->stay_id,
            // By code **and** by name, as every other card on this page: a pet
            // that has been deleted leaves the name the stay kept of it and no
            // card to open (the Registry's 'keeps_name').
            'patient_id' => self::text($s->patient_id),
            'patient' => self::text($s->patient),
            'owner' => self::text($s->owner),
            'cage' => self::text($s->cage),
            'vet' => self::text($s->vet),
            'reason' => self::text($s->reason),
            'status' => (string) $s->status,
            // To the minute, as the hour of an appointment is said: the bar is
            // drawn from the day, and the hour is what its tooltip says.
            'admitted_at' => mb_substr((string) $s->admitted_at, 0, 16),
            'discharged_at' => $s->discharged_at === null ? null : mb_substr((string) $s->discharged_at, 0, 16),
            'expected_discharge' => self::text($s->expected_discharge),
        ], $this->ward->overlapping($monday->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), self::WARD_LIMIT));

        return ['monday' => $monday->format('Y-m-d'), 'date' => $d->format('Y-m-d'), 'stays' => $stays];
    }

    /**
     * The date asked for and the Monday of its week — today's when the date is
     * missing or not a date. The one place either tab works that out.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    private function weekOf(string $date): array
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $d || $d->format('Y-m-d') !== $date) {
            // Carbon's today and not the clock's: «this week» is then the week a
            // test travelled to, as every other dated answer in the app is.
            $d = CarbonImmutable::today()->toDateTimeImmutable();
        }

        return [$d, $d->modify('-'.((int) $d->format('N') - 1).' days')];
    }

    /**
     * The vet's invitation as a week's row carries it, beside the owner's
     * two channels.
     *
     * @param  array{vet: ?string, reach: bool, can: bool, cancel: bool, invited_at: ?string}  $state
     * @return array{invite_reach: bool, can_invite: bool, vet_invited_at: ?string}
     */
    private static function invite(array $state): array
    {
        return ['invite_reach' => $state['reach'], 'can_invite' => $state['can'], 'vet_invited_at' => $state['invited_at']];
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Move or resize a scheduled appointment: a new start ("Y-m-d H:i")
     * keeping its length, or also a new end. Times must be within the clinic
     * hours and on the form's steps (Registry: start_time 'hours' and 'step'
     * — 08:00–20:00, every 15 minutes), and a changed start still ahead.
     * Then saved like any edit, with all its checks (end after start…).
     *
     * @return array the updated appointment
     *
     * @throws RecordException 404 unknown, 409 not scheduled, 422 not an allowed time
     */
    public function move(string $id, string $start, ?string $end = null): array
    {
        $stored = $this->records->show('appointments', $id)['data'];
        if ($stored['status'] !== 'scheduled') {
            throw new RecordException([__('Only scheduled appointments can be moved.')], 409);
        }
        // Its pet deleted (or with its owner): the appointment stands as the day it
        // was booked on, kept by name, and is no longer something to rearrange.
        if (empty($stored['patient_id'])) {
            throw new RecordException([__('An appointment whose pet has been deleted cannot be moved.')], 409);
        }
        $from = $this->time($start, 'start_time');
        $old = new DateTimeImmutable($stored['start_time']);
        $to = match (true) {
            $end !== null => $this->time($end, 'end_time'),
            (bool) $stored['end_time'] => $from->add($old->diff(new DateTimeImmutable($stored['end_time']))),
            default => null,
        };
        $field = Registry::get('appointments')['fields']['start_time'];
        [$open, $close, $step] = [$field['hours'][0] * 60, $field['hours'][1] * 60, $field['step']];
        $minutes = fn (DateTimeImmutable $t) => (int) $t->format('G') * 60 + (int) $t->format('i');
        // No end: it still needs one step before closing; an end on another day never fits.
        $last = $to ? ($to->format('Y-m-d') === $from->format('Y-m-d') ? $minutes($to) : PHP_INT_MAX) : $minutes($from) + $step;
        if ($minutes($from) % $step !== 0 || $last % $step !== 0 || $minutes($from) < $open || $last > $close) {
            throw new RecordException([__('Appointments can only be moved to :from–:to, every :step minutes.', [
                'from' => sprintf('%02d:00', $open / 60), 'to' => sprintf('%02d:00', $close / 60), 'step' => $step,
            ])]);
        }
        // A **past** hour is allowed [249]. It was refused until then, on the
        // reasoning that a booking is a promise and a promise cannot be made
        // backwards; what the clinic actually does with this grid is the other
        // thing — putting right what has already happened. «He came at nine,
        // not at eleven» is a correction, and the only way to make it was the
        // card's own form, over a calendar where the card was right there under
        // the hand. The clinic's hours and the steps still hold, the status
        // rules still hold, and an owner is not written to about an hour that
        // has gone (App\Support\Notifiable), so nothing is sent by mistake.

        return $this->records->update('appointments', $id, [
            'start_time' => $from->format('Y-m-d H:i:s'),
            'end_time' => $to?->format('Y-m-d H:i:s'),
        ] + $stored);
    }

    /**
     * A stay dragged by one of its ends in the ward week [248], and **only
     * while the animal is in** [249]: the day it came in, or the day it is
     * expected out. One end or the other, never both — the ward is a row of
     * days, so what is dragged is a date.
     *
     * A stay that has ended is two facts of record and is left to its card: an
     * animal that went home on Tuesday went home on Tuesday, and a grid where
     * a hand can slip is no place to say otherwise. A stay that is **still
     * on** is the opposite — the day it came in is a fact, kept to the minute
     * the clinic typed (the browser sends the whole stamp back, its own day
     * and that minute), and the day it is expected out is a **plan**, which is
     * what the right-hand end writes. Changing a plan by pulling it is the one
     * thing this grid is better at than a form, and nothing a clinic has to be
     * careful with: `expected_discharge` is what the owner was told to expect
     * and no part of what was done.
     *
     * The discharge itself stays where it belongs — an hour, a status and
     * usually a summary, on the card — so nothing here can send an animal home
     * or bring one back.
     *
     * Everything else is the table's own: it is saved like any edit, so a day
     * expected before the day in is refused by the rule that refuses it on the
     * card (App\Services\HospitalizationService), and a cage that now holds
     * two animals is said afterwards as it is said there.
     *
     * @return array the updated stay
     *
     * @throws RecordException 404 unknown, 409 not in hospital, 422 not a date or against a rule
     */
    public function moveStay(string $id, ?string $admitted, ?string $expected): array
    {
        $stored = $this->records->show('hospitalizations', $id)['data'];
        if ($stored['status'] !== HospitalizationRepository::OPEN) {
            throw new RecordException([__('Only a stay that is still on can be dragged.')], 409);
        }
        $data = [];
        if ($admitted !== null) {
            $data['admitted_at'] = $this->time($admitted, 'admitted_at', 'hospitalizations')->format('Y-m-d H:i:s');
        }
        if ($expected !== null) {
            $data['expected_discharge'] = $this->day($expected, 'expected_discharge');
        }

        return $data === [] ? $stored : $this->records->update('hospitalizations', $id, $data + $stored);
    }

    /** A plain Y-m-d, which is what `expected_discharge` is; anything else is a 422 in the field's own name. */
    private function day(string $value, string $field): string
    {
        $wanted = substr($value, 0, 10);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $wanted);
        if (! $d || $d->format('Y-m-d') !== $wanted) {
            throw new RecordException([__(":field: invalid date/time ':value'", [
                'field' => Registry::fieldLabel('hospitalizations', $field), 'value' => $value,
            ])]);
        }

        return $wanted;
    }

    /** "Y-m-d H:i" (or datetime-local) → a time; RecordException 422 otherwise. */
    private function time(string $value, string $field, string $table = 'appointments'): DateTimeImmutable
    {
        $wanted = str_replace('T', ' ', substr($value, 0, 16));
        $t = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wanted);
        if (! $t || $t->format('Y-m-d H:i') !== $wanted) {
            throw new RecordException([__(":field: invalid date/time ':value'", ['field' => Registry::fieldLabel($table, $field), 'value' => $value])]);
        }

        return $t;
    }
}
