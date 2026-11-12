<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\Appointment;
use App\Repositories\AppointmentRepository;
use App\Support\Notifiable;
use App\Support\Registry;
use DateTimeImmutable;

/** The weekly appointment calendar, and moving appointments on it. */
class CalendarService
{
    public function __construct(private AppointmentRepository $appointments, private RecordService $records) {}

    /**
     * Appointments of the week (Monday–Sunday) containing $date (Y-m-d); the
     * current week if the date is missing or invalid. Optionally one vet's
     * only, or one room's.
     *
     * @return array{monday: string, date: string, appointments: array}
     */
    public function week(string $date, ?string $vetId, ?string $roomId = null): array
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $d || $d->format('Y-m-d') !== $date) {
            $d = new DateTimeImmutable('today');
        }
        $monday = $d->modify('-'.((int) $d->format('N') - 1).' days');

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
                // mobile number, and not at an address the owner hasn't confirmed.
                ...Notifiable::state($a->start_time->format('Y-m-d H:i:s'), $a->patient?->owner?->email,
                    $a->patient?->owner?->email_confirmed_as, $a->patient?->owner?->phone),
                // When the owner was told about it, per channel (null: not yet).
                'sms_sent_at' => $a->sms_sent_at?->format('Y-m-d H:i'),
                'email_sent_at' => $a->email_sent_at?->format('Y-m-d H:i'),
            ])->all();

        return ['monday' => $monday->format('Y-m-d'), 'date' => $d->format('Y-m-d'), 'appointments' => $appointments];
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
        // Resizing keeps the start, so an appointment under way can still be lengthened.
        if ($from != $old && $from->format('Y-m-d H:i:s') <= now()->format('Y-m-d H:i:s')) {
            throw new RecordException([__("An appointment can't be moved to the past.")]);
        }

        return $this->records->update('appointments', $id, [
            'start_time' => $from->format('Y-m-d H:i:s'),
            'end_time' => $to?->format('Y-m-d H:i:s'),
        ] + $stored);
    }

    /** "Y-m-d H:i" (or datetime-local) → a time; RecordException 422 otherwise. */
    private function time(string $value, string $field): DateTimeImmutable
    {
        $wanted = str_replace('T', ' ', substr($value, 0, 16));
        $t = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wanted);
        if (! $t || $t->format('Y-m-d H:i') !== $wanted) {
            throw new RecordException([__(":field: invalid date/time ':value'", ['field' => Registry::fieldLabel('appointments', $field), 'value' => $value])]);
        }

        return $t;
    }
}
