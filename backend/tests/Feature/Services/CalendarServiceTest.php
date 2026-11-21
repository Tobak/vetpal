<?php

namespace Tests\Feature\Services;

use App\Services\CalendarService;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class CalendarServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    public function test_week_includes_monday_morning_to_sunday_night_only(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        foreach (['2026-10-18 23:59:59', '2026-10-19 00:00:00', '2026-10-25 23:59:59', '2026-10-26 00:00:00'] as $t) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $t, 'status' => 'scheduled']);
        }

        $week = app(CalendarService::class)->week('2026-10-22', null);
        $this->assertSame('2026-10-19', $week['monday']);
        $this->assertSame(['2026-10-19 00:00:00', '2026-10-25 23:59:59'], array_column($week['appointments'], 'start_time'));
        $this->assertSame('Λούνα', $week['appointments'][0]['patient']);
    }

    /**
     * Whether the owner can be told, read off the real query rather than a
     * model built by hand: an owner who has confirmed their address can be
     * emailed, and one who has not is shown the button disabled, with the
     * reason beside it. Both come out of columns the eager load has to fetch —
     * leaving one out made every owner look unconfirmed and no email could be
     * sent to anybody.
     */
    public function test_the_notify_buttons_read_the_owner_as_the_rules_need_them(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient(); // Μαρία: a mobile, and an address she has confirmed
        $this->create('appointments', ['patient_id' => $patient->patient_id,
            'start_time' => now()->addDay()->format('Y-m-d H:i:00'), 'status' => 'scheduled']);
        $monday = now()->addDay()->format('Y-m-d');

        $card = app(CalendarService::class)->week($monday, null)['appointments'][0];
        $this->assertSame([true, true, true, true],
            [$card['can_email'], $card['reach_email'], $card['can_sms'], $card['reach_sms']]);
        $this->assertFalse($card['email_unconfirmed']);

        // The same address, unconfirmed: the button is still drawn and says why it can't be used.
        Tenant::table('owners')->update(['email_confirmed_as' => null, 'email_confirmed_at' => null]);
        $card = app(CalendarService::class)->week($monday, null)['appointments'][0];
        $this->assertSame([false, true, true], [$card['can_email'], $card['reach_email'], $card['email_unconfirmed']]);
    }

    /* ------------------------------------- the other tab: the ward's week */

    /**
     * A stay is a **span**, so the week it belongs to is not the week it
     * started in: every one of these four was in the building during the week
     * of the 19th, and only the two outside it are left out.
     */
    public function test_the_ward_week_holds_every_stay_that_was_in_during_it(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $this->seedClinic();
        $records = app(RecordService::class);
        $cage = $records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
        $stay = function (string $name, string $in, ?string $out) use ($records, $cage) {
            $pet = $this->create('patients', ['owner_id' => $this->create('owners', ['name' => "Owner $name"])->owner_id,
                'name' => $name, 'species_id' => $this->speciesId('Dog')])->patient_id;

            return $records->create('hospitalizations', ['patient_id' => $pet, 'cage_id' => $cage,
                'admitted_at' => $in, 'reason' => 'Παρακολούθηση',
                'status' => $out === null ? 'in' : 'discharged', 'discharged_at' => $out])['id'];
        };
        // Over the whole week, into it, out of it, and inside it.
        $over = $stay('Λούνα', '2026-10-10 09:00', null);
        $into = $stay('Μίλο', '2026-10-17 20:00', '2026-10-20 11:00');
        $outOf = $stay('Ρεξ', '2026-10-24 08:00', '2026-10-28 10:00');
        $inside = $stay('Κανέλα', '2026-10-21 08:00', '2026-10-22 18:00');
        // And two that were nowhere near it.
        $stay('Νίκη', '2026-10-01 08:00', '2026-10-05 10:00');
        $stay('Ζωή', '2026-11-02 08:00', null);

        $week = app(CalendarService::class)->ward('2026-10-22');

        $this->assertSame('2026-10-19', $week['monday']);
        $this->assertSame('2026-10-22', $week['date']);
        // Longest in first, which is how a ward is read.
        $this->assertSame([$over, $into, $inside, $outOf], array_column($week['stays'], 'id'));
        $this->assertSame(['Λούνα', 'Μίλο', 'Κανέλα', 'Ρεξ'], array_column($week['stays'], 'patient'));
        // To the minute, as an appointment's hour is said, and the cage by name.
        $this->assertSame('2026-10-10 09:00', $week['stays'][0]['admitted_at']);
        $this->assertNull($week['stays'][0]['discharged_at']);
        $this->assertSame('2026-10-20 11:00', $week['stays'][1]['discharged_at']);
        $this->assertSame('Κλουβί 1', $week['stays'][0]['cage']);
        $this->assertSame('Owner Λούνα', $week['stays'][0]['owner']);
    }

    /**
     * Neither dropdown narrows it: a room is where an appointment is held and
     * has nothing to do with a cage, and an animal in a cage is the practice's
     * charge all day whoever admitted it. The method takes no vet at all —
     * this is what says so.
     */
    public function test_the_ward_week_is_the_whole_clinics(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $vet = $records->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active'])['id'];
        $patient = $this->makePatient();
        $records->create('hospitalizations', ['patient_id' => $patient->patient_id, 'veterinarian_id' => $vet,
            'admitted_at' => '2026-10-20 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'in']);

        $week = app(CalendarService::class)->ward('2026-10-22');

        $this->assertCount(1, $week['stays']);
        $this->assertSame('Ελένη', $week['stays'][0]['vet']);
    }

    /** An unreadable date means this week, exactly as it does for the diary. */
    public function test_an_invalid_date_means_the_current_week_on_both_tabs(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $this->seedClinic();

        $this->assertSame('2026-10-19', app(CalendarService::class)->ward('nonsense')['monday']);
        $this->assertSame('2026-10-19', app(CalendarService::class)->week('nonsense', null)['monday']);
    }

    /**
     * A stay dragged by one of its ends [248][249] changes that end and
     * **nothing else**: the whole stored row goes back with the save, so the
     * reason, the cage, the vet and the status are still the clinic's own
     * words afterwards — a drag on a calendar is not a half-filled form.
     */
    public function test_dragging_a_stay_changes_the_one_day_and_leaves_the_row_alone(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $cage = $records->create('cages', ['name' => 'Κλουβί 1', 'kind' => 'cage'])['id'];
        $patient = $this->makePatient();
        $id = $records->create('hospitalizations', ['patient_id' => $patient->patient_id, 'cage_id' => $cage,
            'admitted_at' => '2026-10-19 23:40', 'reason' => 'Μετεγχειρητική παρακολούθηση',
            'status' => 'in', 'expected_discharge' => '2026-10-21',
            'instructions' => 'Νηστεία ως το πρωί'])['id'];

        $moved = app(CalendarService::class)->moveStay($id, null, '2026-10-24');

        $this->assertSame('2026-10-24', $moved['expected_discharge']);
        $this->assertSame('2026-10-19 23:40:00', $moved['admitted_at']);
        $this->assertSame(['Μετεγχειρητική παρακολούθηση', $cage, 'in', 'Νηστεία ως το πρωί'],
            [$moved['reason'], $moved['cage_id'], $moved['status'], $moved['instructions']]);
    }

    /** Neither end given: nothing is written, and the stay comes back as it stands. */
    public function test_a_drag_that_asks_for_nothing_changes_nothing(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $id = $records->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'admitted_at' => '2026-10-19 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'in'])['id'];

        $same = app(CalendarService::class)->moveStay($id, null, null);

        $this->assertSame('2026-10-19 09:00:00', $same['admitted_at']);
    }

    /** A stay whose pet has been deleted keeps its place, under the name it kept. */
    public function test_a_stay_whose_pet_is_gone_is_still_on_the_ward_week(): void
    {
        $this->seedClinic();
        $records = app(RecordService::class);
        $patient = $this->makePatient();
        $records->create('hospitalizations', ['patient_id' => $patient->patient_id,
            'admitted_at' => '2026-10-20 09:00', 'reason' => 'Παρακολούθηση', 'status' => 'discharged',
            'discharged_at' => '2026-10-23 10:00']);
        // Discharged: an animal still in hospital is not deleted ('held_by').
        $records->delete('patients', $patient->patient_id);

        $stays = app(CalendarService::class)->ward('2026-10-22')['stays'];

        $this->assertCount(1, $stays);
        $this->assertNull($stays[0]['patient_id']);
        $this->assertStringContainsString('Λούνα', (string) $stays[0]['patient']);
    }
}
