<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\User;
use App\Repositories\AppointmentRepository;
use App\Repositories\RecordRepository;
use App\Support\Notifiable;
use App\Support\Registry;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * What the chosen day came to (`day`: its appointments, its visits, the
 * animals the ward held that day, what was taken and what is still owed), the
 * record counts, the next scheduled
 * appointments from that date (today's from the current hour on), and the
 * reminders' notifications due within a week of it, and the materials running
 * low or expiring.
 *
 * It also carries what the dashboard's two «tell everyone» buttons would send
 * from that day (`notify`), counted by the very rules that would send it, and
 * the **ward** (`hospital`): the animals that are in the clinic now.
 *
 * Filtered to one vet (the dashboard's «All vets» dropdown), the two lists —
 * and the two buttons with them — hold only that doctor's: their scheduled
 * appointments and the occurrences of the reminders that name them. The record
 * counts, the space and the materials are the clinic's own and never one
 * doctor's, so they stay as they are.
 */
class DashboardService
{
    private const UPCOMING = 10;

    public function __construct(private RecordRepository $records, private AppointmentRepository $appointments,
        private NotificationService $notifications, private StockService $stock, private StorageService $storage,
        private NotifyService $notify, private AccountingService $accounting,
        private AppointmentRequestService $requests, private HospitalizationService $ward) {}

    /**
     * @param  string  $date  Y-m-d: list scheduled appointments from that day on; today from the current hour on if empty or invalid
     * @param  ?User  $user  the signed-in account, for how full its space is; left out when there is none
     * @param  ?string  $vetId  only this vet's appointments and reminders; all of them when empty
     * @return array{date: string, day: array<string, float|int>, counts: array<string, int>, upcoming: array, notifications: array, stock: array, notify: array, requests: array{count: int, rows: array}, hospital: array{count: int, rows: array}, vet: string|null, storage?: array}
     */
    public function summary(string $date = '', ?User $user = null, ?string $vetId = null): array
    {
        $vet = $vetId ?: null;
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $from || $from->format('Y-m-d') !== $date) {
            $from = CarbonImmutable::now()->startOfDay()->toDateTimeImmutable();
        }
        $counts = [];
        foreach (array_keys(Registry::TABLES) as $table) {
            $counts[$table] = $this->records->count($table);
        }
        // The one counter card that is not a table but a category of one: the
        // controlled drugs the clinic keeps, which it is answerable for by law
        // and reads in their own register. Keyed by the enum's own code, so it
        // can't be mistaken for a table.
        $counts['controlled'] = $this->records->count('products', ['category' => 'controlled']);
        $upcoming = $this->appointments->upcoming($this->listFrom($from), self::UPCOMING, $vet)
            ->map(fn (Appointment $a) => [
                'id' => $a->appointment_id,
                'start_time' => $a->start_time->format('Y-m-d H:i'),
                // By code as well as by name: the dashboard links to the patient's card
                // — and has no code to link to where the pet has been deleted and only
                // the name it kept is left (the Registry's 'keeps_name'), as for the vet
                // and the room beside it.
                'patient_id' => $a->patient?->patient_id,
                'patient' => $a->patient->name ?? $a->patient_name,
                'reason' => $a->reason,
                'vet' => $a->veterinarian->name ?? $a->veterinarian_name,
                // The room by name, shown only where the clinic has more than one.
                'room' => $a->room->name ?? $a->room_name,
                // Whether the owner can be told at all, and whether each channel reaches
                // them at all: not about a time that has gone, not without an email or a
                // mobile number, and not at an address the owner hasn't confirmed.
                ...Notifiable::state($a->start_time->format('Y-m-d H:i'), $a->patient?->owner?->email,
                    $a->patient?->owner?->email_confirmed_as, $a->patient?->owner?->phone),
                // When the owner was told about it, per channel (null: not yet).
                'sms_sent_at' => $a->sms_sent_at?->format('Y-m-d H:i'),
                'email_sent_at' => $a->email_sent_at?->format('Y-m-d H:i'),
            ])->all();

        return [
            'date' => $from->format('Y-m-d'), 'day' => $this->day($from), 'counts' => $counts, 'upcoming' => $upcoming,
            // The vet the lists are filtered to, as the server read it: the dropdown
            // then shows what is actually listed, not what was asked for.
            'vet' => $vet,
            'notifications' => $this->notifications->shownOn(CarbonImmutable::instance($from), $vet),
            // What the two «tell everyone» buttons would send from this day, so each
            // says so before it is pressed (App\Services\NotifyService::pending).
            'notify' => $this->notify->pending($from->format('Y-m-d'), $vet),
            'stock' => $this->stock->alerts(CarbonImmutable::instance($from)),
            // What the owners' portal has asked for and nobody has answered.
            // Not filtered by the vet dropdown and not dated by the day being
            // read: a request names no doctor and no hour, and one left waiting
            // is waiting whichever day the dashboard is looking at.
            'requests' => $this->requests->queue(),
            // Who is in the ward. Undated and **not** filtered by the vet
            // dropdown, as the requests queue above is not, and for a reason of
            // its own: an animal in a cage is the practice's charge all day,
            // whoever admitted it, so hiding it from the doctor on duty because
            // a colleague wrote the stay is the one mistake this block must not
            // make. A stay is also open or it is not — the day being read says
            // nothing about it.
            'hospital' => $this->ward->board(),
            ...($user === null ? [] : ['storage' => $this->storage->summary($user)]),
        ];
    }

    /**
     * What the day itself came to: the appointments it holds, the visits
     * written on it, how many animals the ward held [242], what was taken that
     * day and what the clinic is still owed. The figures the dashboard opens on
     — a day of work, where it used to open on how many species and breeds the
     * reference lists hold, which no decision follows from.
     *
     * The clinic's own, never one doctor's, by the same rule as the record
     * counts, the space and the materials above: a visit carries no vet at
     * all, money is nobody's in particular, and an animal in a cage is the
     * practice's charge whoever admitted it, so a half-filtered row of figures
     * would say less than an honest unfiltered one. The lists below are the
     * vet's; these are the practice's.
     *
     * Owed is the one figure with no date in it: a debt is owed now or it is
     * not (App\Services\AccountingService::dayMoney).
     *
     * @return array{appointments: int, visits: int, hospitalizations: int, collected_eur: float, owed_eur: float, owed_entries: int}
     */
    private function day(DateTimeImmutable $from): array
    {
        $day = $from->format('Y-m-d');

        return [
            'appointments' => $this->appointments->countBetween($day.' 00:00:00',
                $from->modify('+1 day')->format('Y-m-d').' 00:00:00'),
            'visits' => $this->records->count('clinical_history', ['visit_date' => $day]),
            // How many animals the ward held that day [242], beside the visits
            // written on it: a stay is a **span**, so this is the overlap the
            // calendar's ward week asks and not the admissions of the day — an
            // animal in since Monday is in the clinic on Thursday.
            'hospitalizations' => $this->ward->onDay($day),
            ...$this->accounting->dayMoney($day),
        ];
    }

    /**
     * Today's appointments start at the current hour, so the hours already gone
     * drop off the list; another day's start at midnight.
     */
    private function listFrom(DateTimeImmutable $day): DateTimeInterface
    {
        $now = CarbonImmutable::now();

        return $day->format('Y-m-d') === $now->format('Y-m-d') ? $now->startOfHour() : $day;
    }
}
