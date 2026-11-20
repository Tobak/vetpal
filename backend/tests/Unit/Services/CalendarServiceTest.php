<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Room;
use App\Models\Veterinarian;
use App\Repositories\AppointmentRepository;
use App\Repositories\HospitalizationRepository;
use App\Services\CalendarService;
use App\Services\RecordService;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class CalendarServiceTest extends TestCase
{
    /** A service whose RecordService holds appointment A1 as given. */
    private function serviceWith(array $stored, ?array $expectUpdate = null): CalendarService
    {
        $records = Mockery::mock(RecordService::class);
        $records->shouldReceive('show')->with('appointments', 'A1')->andReturn(['data' => $stored + ['appointment_id' => 'A1', 'patient_id' => 'P001']]);
        if ($expectUpdate) {
            $records->shouldReceive('update')->once()
                ->withArgs(fn ($t, $id, $data) => $t === 'appointments' && $id === 'A1' && array_intersect_key($data, $expectUpdate) === $expectUpdate)
                ->andReturn($expectUpdate);
        } else {
            $records->shouldNotReceive('update');
        }

        return new CalendarService(Mockery::mock(AppointmentRepository::class), $records,
            Mockery::mock(HospitalizationRepository::class));
    }

    public function test_move_keeps_the_length_and_saves_through_record_service(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $stored = ['status' => 'scheduled', 'start_time' => '2026-10-23 10:00:00', 'end_time' => '2026-10-23 10:45:00'];
        $this->serviceWith($stored, ['start_time' => '2026-10-24 15:15:00', 'end_time' => '2026-10-24 16:00:00'])->move('A1', '2026-10-24 15:15');
        $this->serviceWith(['end_time' => null] + $stored, ['start_time' => '2026-10-23 08:00:00', 'end_time' => null])->move('A1', '2026-10-23T08:00');
    }

    public function test_resize_sets_the_end_even_while_the_appointment_is_under_way(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $stored = ['status' => 'scheduled', 'start_time' => '2026-10-23 10:00:00', 'end_time' => '2026-10-23 10:30:00'];
        $this->serviceWith($stored, ['start_time' => '2026-10-23 10:00:00', 'end_time' => '2026-10-23 11:15:00'])->move('A1', '2026-10-23 10:00', '2026-10-23 11:15');
        $this->serviceWith(['end_time' => null] + $stored, ['end_time' => '2026-10-23 10:15:00'])->move('A1', '2026-10-23 10:00', '2026-10-23T10:15');
        // Started at 11:30 today: its start stays, so lengthening it is fine.
        $now = ['status' => 'scheduled', 'start_time' => '2026-10-22 11:30:00', 'end_time' => '2026-10-22 12:00:00'];
        $this->serviceWith($now, ['end_time' => '2026-10-22 12:45:00'])->move('A1', '2026-10-22 11:30', '2026-10-22 12:45');

        foreach (['2026-10-23 10:20', '2026-10-23 20:15', '2026-10-24 09:00'] as $end) {
            try {
                $this->serviceWith($stored)->move('A1', '2026-10-23 10:00', $end);
                $this->fail("end $end should be refused");
            } catch (RecordException $e) {
                $this->assertSame(['Appointments can only be moved to 08:00–20:00, every 15 minutes.'], $e->errors, $end);
            }
        }
    }

    public function test_move_refuses_other_statuses_off_step_times_and_after_hours(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $stored = ['status' => 'scheduled', 'start_time' => '2026-10-23 10:00:00', 'end_time' => '2026-10-23 11:00:00'];
        $cases = [
            [['status' => 'completed'] + $stored, '2026-10-24 10:00', 409, 'Only scheduled appointments can be moved.'],
            // Its pet deleted (or with its owner): kept by name, no longer moved.
            [['patient_id' => null] + $stored, '2026-10-24 10:00', 409, 'An appointment whose pet has been deleted cannot be moved.'],
            [$stored, '2026-10-24 10:10', 422, 'Appointments can only be moved to 08:00–20:00, every 15 minutes.'],
            [$stored, '2026-10-24 07:45', 422, 'Appointments can only be moved to 08:00–20:00, every 15 minutes.'],
            [$stored, '2026-10-24 19:15', 422, 'Appointments can only be moved to 08:00–20:00, every 15 minutes.'], // would end 20:15
            [$stored, 'tomorrow', 422, "Start Time: invalid date/time 'tomorrow'"],
        ];
        foreach ($cases as [$row, $start, $status, $message]) {
            try {
                $this->serviceWith($row)->move('A1', $start);
                $this->fail("$start should be refused");
            } catch (RecordException $e) {
                $this->assertSame([$status, [$message]], [$e->status, $e->errors], $start);
            }
        }
        $this->serviceWith($stored, ['start_time' => '2026-10-24 19:00:00'])->move('A1', '2026-10-24 19:00'); // ends 20:00: fine
        // And **backwards** [249]: a card is dropped on an hour that has gone to
        // put right what the day really was, which is half of what this grid is
        // for. The clinic's hours and the steps are what still hold.
        $this->serviceWith($stored, ['start_time' => '2026-10-21 09:00:00'])->move('A1', '2026-10-21 09:00');
    }

    private function serviceExpecting(string $from, string $to, ?string $vet, array $appointments = [], ?string $room = null): CalendarService
    {
        $repo = Mockery::mock(AppointmentRepository::class);
        $repo->shouldReceive('between')->once()
            ->withArgs(fn (DateTimeInterface $f, DateTimeInterface $t, $v, $r) => $f->format('Y-m-d') === $from && $t->format('Y-m-d') === $to
                && $v === $vet && $r === $room)
            ->andReturn(new Collection($appointments));

        return new CalendarService($repo, Mockery::mock(RecordService::class),
            Mockery::mock(HospitalizationRepository::class));
    }

    public function test_any_date_maps_to_its_monday_to_sunday_week(): void
    {
        foreach (['2026-10-19' => '2026-10-19', '2026-10-21' => '2026-10-19', '2026-10-25' => '2026-10-19', '2027-01-01' => '2026-12-28', '2024-02-29' => '2024-02-26'] as $date => $monday) {
            $next = date('Y-m-d', strtotime("$monday +7 days"));
            $week = $this->serviceExpecting($monday, $next, null)->week($date, null);
            $this->assertSame([$monday, $date], [$week['monday'], $week['date']], $date);
        }
    }

    public function test_invalid_dates_use_the_current_week_and_empty_vet_means_all(): void
    {
        $monday = now()->startOfWeek()->format('Y-m-d');
        foreach (['', 'garbage', '2026-02-30', '2026-13-01'] as $date) {
            $this->assertSame($monday, $this->serviceExpecting($monday, now()->startOfWeek()->addDays(7)->format('Y-m-d'), null)->week($date, '')['monday']);
        }
        $this->serviceExpecting('2026-10-19', '2026-10-26', 'V001')->week('2026-10-21', 'V001');
    }

    /**
     * The names a card is read by — and the ones the appointment **kept** where the
     * pet, the vet or the room has been deleted, since what the clinic did on a day
     * stands whatever becomes of what it was about.
     */
    public function test_appointments_are_flattened_with_patient_vet_and_room_names(): void
    {
        $a = new Appointment(['appointment_id' => 'A001', 'start_time' => '2026-10-20 09:00:00', 'end_time' => null, 'status' => 'completed',
            'reason' => 'Εμβόλιο', 'sms_sent_at' => '2026-10-19 18:04:11', 'vet_invited_at' => '2026-10-19 18:05:00']);
        $a->setRelation('patient', new Patient(['patient_id' => 'P001', 'name' => 'Λούνα']));
        $a->setRelation('veterinarian', new Veterinarian(['name' => 'Δρ. Κ', 'email' => 'k@example.com']));
        $a->setRelation('room', new Room(['name' => 'Χειρουργείο']));
        // Its pet, its vet and its room have all been deleted: the appointment stands,
        // under the names it kept of them (the Registry's 'keeps_name') — and with no
        // patient_id, which is what says there is no card to open.
        $b = new Appointment(['appointment_id' => 'A002', 'start_time' => '2026-10-21 10:00:00', 'end_time' => '2026-10-21 10:30:00',
            'status' => 'scheduled', 'reason' => null, 'patient_name' => 'Μίλο — Γιώργος Δήμου', 'veterinarian_name' => 'Δρ. Π',
            'room_name' => 'Αίθουσα 2']);
        $b->setRelation('patient', null);
        $b->setRelation('veterinarian', null);
        $b->setRelation('room', null);

        $week = $this->serviceExpecting('2026-10-19', '2026-10-26', null, [$a, $b])->week('2026-10-21', null);
        $this->assertSame([
            // The owner was told about the first one by SMS, to the minute, and not by
            // email. Neither can be told anything now: both times are behind us, and
            // these patients have no owner to reach (App\Support\Notifiable).
            ['id' => 'A001', 'start_time' => '2026-10-20 09:00:00', 'end_time' => null, 'status' => 'completed', 'reason' => 'Εμβόλιο',
                'patient_id' => 'P001', 'patient' => 'Λούνα', 'vet' => 'Δρ. Κ', 'room' => 'Χειρουργείο', 'can_sms' => false, 'can_email' => false,
                'reach_sms' => false, 'reach_email' => false, 'email_unconfirmed' => false, 'opted_out' => false,
                'sms_sent_at' => '2026-10-19 18:04', 'email_sent_at' => null,
                // Its vet has an address, and was sent it; it is past, so not again.
                'invite_reach' => true, 'can_invite' => false, 'vet_invited_at' => '2026-10-19 18:05'],
            ['id' => 'A002', 'start_time' => '2026-10-21 10:00:00', 'end_time' => '2026-10-21 10:30:00', 'status' => 'scheduled', 'reason' => null,
                'patient_id' => null, 'patient' => 'Μίλο — Γιώργος Δήμου', 'vet' => 'Δρ. Π', 'room' => 'Αίθουσα 2',
                'can_sms' => false, 'can_email' => false,
                'reach_sms' => false, 'reach_email' => false, 'email_unconfirmed' => false, 'opted_out' => false,
                'sms_sent_at' => null, 'email_sent_at' => null,
                'invite_reach' => false, 'can_invite' => false, 'vet_invited_at' => null],
        ], $week['appointments']);
    }

    /** One room's week: the filter is the repository's, exactly as the vet's is. */
    public function test_a_room_narrows_the_week_and_an_empty_one_means_all(): void
    {
        $this->assertSame('2026-10-19', $this->serviceExpecting('2026-10-19', '2026-10-26', null, [], 'W002')
            ->week('2026-10-21', null, 'W002')['monday']);
        $this->assertSame('2026-10-19', $this->serviceExpecting('2026-10-19', '2026-10-26', null, [], null)
            ->week('2026-10-21', null, '')['monday']);
    }
}
