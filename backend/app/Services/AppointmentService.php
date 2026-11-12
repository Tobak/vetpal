<?php

namespace App\Services;

use App\Models\Appointment;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use DateTimeImmutable;

/**
 * What is worth saying about an appointment that has been saved, without
 * refusing it: the room it is in is taken at that hour.
 *
 * A clinic double-books a room on purpose often enough — a nail clip during a
 * long surgery, two vets sharing a room, an owner who is simply there — so
 * this is a warning and never a refusal, which is also why it is asked after
 * the write (App\Services\RecordService::warnings) rather than as a table
 * 'validator'. The Registry names it the appointments' 'warner'.
 */
class AppointmentService
{
    /** A booking with no end time holds the room for this long, exactly as the calendar draws it. */
    public const ASSUMED_MINUTES = 30;

    public function __construct(private AppointmentRepository $appointments, private RecordRepository $records) {}

    /**
     * The clashes the clinic should know about, in the order of the day.
     *
     * @return string[]
     */
    public function rowWarnings(array $row): array
    {
        // Only a booking that holds the room: a cancelled, completed or no-show
        // appointment takes nothing, and one left room-less by a deleted room is
        // in no room to clash in.
        if (($row['status'] ?? null) !== 'scheduled' || ($row['room_id'] ?? null) === null) {
            return [];
        }
        $from = (string) $row['start_time'];
        $to = (string) ($row['end_time'] ?: self::ends($from));
        $room = (string) ($this->records->value('rooms', (string) $row['room_id'], 'name') ?? $row['room_id']);

        $out = [];
        foreach ($this->appointments->clashesIn((string) $row['room_id'], $from, $to,
            (string) $row['appointment_id'], self::ASSUMED_MINUTES) as $clash) {
            $said = ['room' => $room, 'from' => $clash->start_time->format('H:i'), 'to' => self::until($clash)];
            // Whose booking it is: the pet by name, or by the name the appointment kept
            // of a pet since deleted (the Registry's 'keeps_name'). With neither — which
            // takes a row saved before there was a name to keep — the clash is said
            // without it, never by the appointment's code, which says nothing to anyone.
            $patient = $clash->patient->name ?? $clash->patient_name;
            $out[] = $patient === null
                ? __('Room «:room» is taken :from–:to.', $said)
                : __('Room «:room» is taken :from–:to (:patient).', $said + ['patient' => $patient]);
        }

        return $out;
    }

    /** When a booking that started at $start lets the room go, having no end of its own. */
    private static function ends(string $start): string
    {
        return (new DateTimeImmutable($start))->modify('+'.self::ASSUMED_MINUTES.' minutes')->format('Y-m-d H:i:s');
    }

    /** The hour a clashing appointment runs to, its assumed length included. */
    private static function until(Appointment $clash): string
    {
        return ($clash->end_time ?? $clash->start_time->copy()->addMinutes(self::ASSUMED_MINUTES))->format('H:i');
    }
}
