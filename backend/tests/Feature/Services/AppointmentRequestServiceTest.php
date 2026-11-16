<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Mail\AppointmentRequested;
use App\Models\User;
use App\Services\AppointmentRequestService;
use App\Services\RecordService;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * An owner asking for an appointment, against a real database.
 *
 * What is proved here is the part that cannot be proved with mocks: the row
 * lands under the **clinic's** id and not the asker's word for it, a pet that
 * is not theirs is a 404, the cap and the horizon hold, withdrawing works
 * exactly once, and a request is never an appointment — nothing of it reaches
 * the appointments table until the clinic says so.
 */
class AppointmentRequestServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private AppointmentRequestService $service;

    private object $pet;

    private object $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Mail::fake();
        // A fixed morning, so «today» and the horizon mean the same thing every run.
        CarbonImmutable::setTestNow('2026-11-16 08:00:00');
        $this->seedClinic();
        $this->owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL, 'phone' => '6900000001']);
        $this->pet = $this->create('patients', ['owner_id' => $this->owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog')]);
        $this->service = app(AppointmentRequestService::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Who the signed-in reader is, in the clinics' own terms. */
    private function who(): PortalOwner
    {
        return PortalOwner::of(self::EMAIL, [
            (object) ['user_id' => $this->user->id, 'owner_id' => $this->owner->owner_id,
                'clinic' => $this->user->name, 'clinic_email' => $this->user->email, 'clinic_locale' => 'el'],
        ]);
    }

    /** @param  array<string, mixed>  $input */
    /** A scheduled appointment for the pet the asks are about. */
    private function anAppointment(): object
    {
        return Tenant::act($this->user->id, fn () => $this->create('appointments', [
            'patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => '2026-11-24 10:00:00', 'status' => 'scheduled']));
    }

    private function ask(array $input = []): array
    {
        return $this->service->make($this->who(), $this->user->id, $this->pet->patient_id, $input + [
            'preferred_date' => '2026-11-24', 'part_of_day' => 'morning', 'urgency' => 'asap', 'reason' => 'Εμβόλιο',
        ]);
    }

    public function test_the_ask_lands_under_the_clinic_whose_client_they_are(): void
    {
        $made = $this->ask(['second_date' => '2026-11-26']);

        $this->assertSame('X001', $made['id']);
        $this->assertSame($this->user->id, $made['clinic_id']);
        $this->assertSame('Λούνα', $made['patient']);
        $this->assertSame('2026-11-24', $made['preferred_date']);
        $this->assertSame('2026-11-26', $made['second_date']);
        $this->assertSame('morning', $made['part_of_day']);
        $this->assertSame('pending', $made['status']);
        $this->assertSame('2026-11-16 08:00:00', $made['requested_at']);

        $row = Tenant::act($this->user->id, fn () => Tenant::table('appointment_requests')->first());
        $this->assertSame($this->user->id, (int) $row->user_id);
        $this->assertSame($this->pet->patient_id, $row->patient_id);
        $this->assertSame($this->user->id, (int) $row->patient_user_id, 'the user copy of the link, as for any record');
    }

    /** The whole point of the shape: there is no hour, and nothing is booked. */
    public function test_a_request_is_not_an_appointment(): void
    {
        $this->ask();

        $this->assertSame(0, Tenant::act($this->user->id, fn () => Tenant::table('appointments')->count()));
        $this->assertNull($this->service->theirs($this->who())[0]['appointment_id']);
    }

    public function test_a_pet_that_is_not_theirs_is_a_404(): void
    {
        $theirs = $this->create('owners', ['name' => 'Κώστας', 'email' => 'kostas@example.com']);
        $notTheirPet = $this->create('patients', ['owner_id' => $theirs->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);

        $this->expectException(RecordException::class);
        $this->service->make($this->who(), $this->user->id, $notTheirPet->patient_id, ['preferred_date' => '2026-11-24']);
    }

    /**
     * A practice they are not a client of is a 404, **even though the pet
     * code exists there**: codes repeat between clinics (P001 is everybody's
     * first animal), so the pair is the only thing that means one pet, and
     * PortalOwner::at of a clinic they are nobody's client at is an empty set
     * that matches nothing.
     */
    public function test_a_practice_they_are_not_a_client_of_is_a_404(): void
    {
        $other = $this->otherClinic();
        $elsewhere = Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Άλλη ιδιοκτήτρια', 'email' => 'alli@example.com']);

            return $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα',
                'species_id' => $this->speciesId('Dog')]);
        });
        // The same code at both practices.
        $this->assertSame($this->pet->patient_id, $elsewhere->patient_id);

        $this->expectException(RecordException::class);
        $this->service->make($this->who(), $other->id, $elsewhere->patient_id, ['preferred_date' => '2026-11-24']);
    }

    public function test_a_day_that_has_gone_and_a_day_past_the_horizon_are_both_refused(): void
    {
        foreach (['2026-11-15', '2027-09-01'] as $day) {
            try {
                $this->ask(['preferred_date' => $day]);
                $this->fail("$day should have been refused");
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
            }
        }
        // Today itself is fine: a clinic may be able to see them this afternoon.
        $this->assertSame('2026-11-16', $this->ask(['preferred_date' => '2026-11-16'])['preferred_date']);
    }

    public function test_the_second_choice_has_to_be_a_later_day(): void
    {
        $this->expectException(RecordException::class);
        $this->ask(['second_date' => '2026-11-24']);
    }

    public function test_an_owner_may_have_only_so_many_waiting_at_one_practice(): void
    {
        for ($i = 0; $i < AppointmentRequestService::MAX_PENDING; $i++) {
            $this->ask();
        }

        try {
            $this->ask();
            $this->fail('the cap should have refused the sixth');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertCount(AppointmentRequestService::MAX_PENDING, $this->service->theirs($this->who()));
    }

    /** The cap is per practice: an answered request is not one waiting. */
    public function test_an_answered_request_frees_the_cap_again(): void
    {
        for ($i = 0; $i < AppointmentRequestService::MAX_PENDING; $i++) {
            $this->ask();
        }
        Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'declined'));

        $this->assertSame('X006', $this->ask()['id']);
    }

    public function test_a_reason_is_cut_rather_than_refused_and_is_one_line(): void
    {
        $made = $this->ask(['reason' => "Εμβόλιο\nκαι κουτσαίνει  λίγο".str_repeat('!', 300)]);

        $this->assertStringStartsWith('Εμβόλιο και κουτσαίνει λίγο', $made['reason']);
        $this->assertSame(AppointmentRequestService::MAX_REASON, mb_strlen($made['reason']));
    }

    public function test_an_unknown_part_of_the_day_falls_back_to_the_registrys_default(): void
    {
        $made = $this->ask(['part_of_day' => 'at dawn', 'urgency' => 'immediately']);

        $this->assertSame('any', $made['part_of_day']);
        $this->assertSame('whenever', $made['urgency']);
    }

    public function test_withdrawing_works_once_and_then_says_so(): void
    {
        $this->ask();

        $this->service->withdraw($this->who(), $this->user->id, 'X001');
        $this->assertSame('withdrawn', $this->service->theirs($this->who())[0]['status']);

        try {
            $this->service->withdraw($this->who(), $this->user->id, 'X001');
            $this->fail('a second withdraw should be refused');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function test_the_clinic_is_told_by_email_at_its_own_address(): void
    {
        $this->ask();

        Mail::assertSent(AppointmentRequested::class, function (AppointmentRequested $mail) {
            $words = $mail->words();
            $this->assertStringContainsString('Λούνα', $words['heading']);
            $this->assertStringContainsString('2026-11-24', implode(' ', $words['lines']));
            $this->assertSame('Εμβόλιο', $words['reason']);
            // The part of the day is named as the Registry names it, so the
            // message and the clinic's own form cannot say it differently.
            $this->assertStringContainsString('Morning (08:00–12:00)', implode(' ', $words['lines']));
            // And the message says outright that no hour was chosen, so nobody
            // reads that range as one.
            $this->assertStringContainsString('chose no hour', $words['footer']);

            return $mail->hasTo($this->user->email);
        });
    }

    /** The ask is already written: a mail server that is down must not lose it. */
    public function test_a_refused_email_still_leaves_the_request_written(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $made = $this->ask();

        $this->assertSame('X001', $made['id']);
        $this->assertSame('pending', $made['status']);
    }

    /* ------------------------------------------------------ the clinic's side */

    public function test_booking_one_stamps_it_with_the_appointment_it_became(): void
    {
        $this->ask();
        $appointment = Tenant::act($this->user->id, fn () => $this->create('appointments', [
            'patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => '2026-11-24 10:00:00', 'status' => 'scheduled']));

        $answered = Tenant::act($this->user->id,
            fn () => $this->service->answer('X001', 'booked', $appointment->appointment_id));

        $this->assertSame('booked', $answered['status']);
        $this->assertSame($appointment->appointment_id, $answered['appointment_id']);
        $this->assertSame('2026-11-16 08:00:00', $answered['answered_at']);
        // And the owner reads it as booked, with the appointment itself now in
        // what is coming — which is how they learn the hour.
        $this->assertSame('booked', $this->service->theirs($this->who())[0]['status']);
    }

    public function test_an_appointment_of_another_practice_cannot_be_the_answer(): void
    {
        $this->ask();
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, function () {
            $owner = $this->create('owners', ['name' => 'Άλλος', 'email' => 'allos@example.com']);
            $pet = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Ρεξ',
                'species_id' => $this->speciesId('Dog')]);

            return $this->create('appointments', ['patient_id' => $pet->patient_id, 'room_id' => $this->roomId(),
                'start_time' => '2026-11-24 10:00:00', 'status' => 'scheduled']);
        });

        $this->expectException(RecordException::class);
        Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'booked', $theirs->appointment_id));
    }

    /* ------------------- an appointment's own side of the link [203] */

    public function test_an_appointments_card_is_offered_its_animals_waiting_asks(): void
    {
        $this->ask();
        $appointment = $this->anAppointment();

        $state = Tenant::act($this->user->id, fn () => $this->service->stateFor($appointment->appointment_id));

        $this->assertNotNull($state);
        $this->assertNull($state['answered']);
        $this->assertCount(1, $state['open']);
        $this->assertSame('X001', $state['open'][0]['id']);
        $this->assertSame('Λούνα', $state['open'][0]['patient']);
    }

    /**
     * Connecting is the same one answer the dashboard gives, so it closes the
     * ask the same way: off the queue, «booked», with this appointment on it.
     */
    public function test_connecting_closes_the_ask_and_the_card_then_shows_it_as_answered(): void
    {
        $this->ask();
        $appointment = $this->anAppointment();

        Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'booked', $appointment->appointment_id));
        $state = Tenant::act($this->user->id, fn () => $this->service->stateFor($appointment->appointment_id));

        $this->assertSame('X001', $state['answered']['id']);
        $this->assertSame('booked', $state['answered']['status']);
        $this->assertSame([], $state['open']);
        $this->assertSame(0, Tenant::act($this->user->id, fn () => $this->service->waiting()));
    }

    /**
     * An ask is about one animal. An appointment for another cannot answer it
     * — the owner would be told their request was booked and find an hour
     * belonging to somebody else's pet.
     */
    public function test_an_appointment_for_another_animal_cannot_be_the_answer(): void
    {
        $this->ask();
        $elsewhere = Tenant::act($this->user->id, function () {
            $owner = $this->create('owners', ['name' => 'Γιάννης', 'email' => 'giannis@example.com']);
            $pet = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Ρεξ',
                'species_id' => $this->speciesId('Dog')]);

            return $this->create('appointments', ['patient_id' => $pet->patient_id, 'room_id' => $this->roomId(),
                'start_time' => '2026-11-24 10:00:00', 'status' => 'scheduled']);
        });

        // Not offered on that appointment's card, and refused if asked for anyway.
        $this->assertNull(Tenant::act($this->user->id, fn () => $this->service->stateFor($elsewhere->appointment_id)));
        $this->expectException(RecordException::class);
        Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'booked', $elsewhere->appointment_id));
    }

    public function test_an_appointment_with_nothing_to_say_has_no_part_at_all(): void
    {
        // No ask waiting and none answered: the card draws nothing.
        $this->assertNull(Tenant::act($this->user->id,
            fn () => $this->service->stateFor($this->anAppointment()->appointment_id)));
    }

    public function test_an_appointment_this_clinic_has_not_got_says_nothing(): void
    {
        $this->assertNull(Tenant::act($this->user->id, fn () => $this->service->stateFor('A999')));
    }

    public function test_a_request_is_answered_exactly_once(): void
    {
        $this->ask();
        Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'declined'));

        try {
            Tenant::act($this->user->id, fn () => $this->service->answer('X001', 'declined'));
            $this->fail('the second answer should be refused');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function test_the_queue_is_what_the_clinic_has_not_answered_soonest_first(): void
    {
        $this->ask(['preferred_date' => '2026-12-01']);
        $this->ask(['preferred_date' => '2026-11-20']);
        $this->ask(['preferred_date' => '2026-11-25']);
        Tenant::act($this->user->id, fn () => $this->service->answer('X003', 'declined'));

        $queue = Tenant::act($this->user->id, fn () => $this->service->queue());

        $this->assertSame(2, $queue['count']);
        $this->assertSame(['2026-11-20', '2026-12-01'], array_column($queue['rows'], 'preferred_date'));
        $this->assertSame('Μαρία Παπαδοπούλου', $queue['rows'][0]['owner']);
    }

    /**
     * The badge's number is the queue's count and nothing else — the same
     * answer, from the one query a navbar may ask for on a timer.
     */
    public function test_the_waiting_count_agrees_with_the_queue(): void
    {
        $this->ask(['preferred_date' => '2026-12-01']);
        $this->ask(['preferred_date' => '2026-11-20']);

        Tenant::act($this->user->id, function () {
            $this->assertSame(2, $this->service->waiting());
            $this->assertSame($this->service->queue()['count'], $this->service->waiting());

            $this->service->answer('X001', 'declined');
            $this->assertSame(1, $this->service->waiting());
        });
    }

    /** A clinic sees its own queue and no other's. */
    public function test_the_queue_is_one_practices_own(): void
    {
        $this->ask();
        $other = $this->otherClinic();

        $this->assertSame(0, Tenant::act($other->id, fn () => $this->service->queue()['count']));
        $this->assertSame(1, Tenant::act($this->user->id, fn () => $this->service->queue()['count']));
    }

    /**
     * Deleting the animal leaves the ask standing under the name it kept
     * (the Registry's 'keeps_name'), as an appointment does: what was asked
     * for still says what it was about.
     */
    public function test_a_deleted_pet_leaves_the_request_under_the_name_it_kept(): void
    {
        $this->ask();

        Tenant::act($this->user->id, fn () => app(RecordService::class)
            ->delete('patients', $this->pet->patient_id));

        $row = Tenant::act($this->user->id, fn () => Tenant::table('appointment_requests')->first());
        $this->assertNull($row->patient_id);
        // The name as the app describes a patient — the animal and whose it is,
        // which is what every other kept name holds too (the delete writes it).
        $this->assertSame('Λούνα — Μαρία Παπαδοπούλου', $row->patient_name);
    }

    /** A clinic deleted takes its requests with it, as it takes its records. */
    public function test_deleting_the_clinic_takes_its_requests_with_it(): void
    {
        $this->ask();

        User::whereKey($this->user->id)->delete();

        $this->assertSame(0, DB::table('appointment_requests')->count());
    }
}
