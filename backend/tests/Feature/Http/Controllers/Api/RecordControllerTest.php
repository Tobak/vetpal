<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Support\Registry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** /api/records/{table} over HTTP on the real database. */
class RecordControllerTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        app()->setLocale('en');
    }

    /* ------------------------------------------------------------- create */

    public function test_create_generates_the_next_id(): void
    {
        $patient = $this->makePatient();
        $this->api()->getJson('/api/records/appointments/next-id')->assertJsonPath('id', 'A001');
        $this->api()->postJson('/api/records/appointments', [
            'appointment_id' => 'A999', // ignored: IDs are generated
            'patient_id' => $patient->patient_id, 'start_time' => '2026-10-21T10:00', 'status' => 'scheduled',
        ])->assertCreated()->assertJsonPath('data.appointment_id', 'A001')->assertJsonPath('data.start_time', '2026-10-21 10:00:00')
            // The message names the kind of record, not just "record".
            ->assertJsonPath('message', 'Appointment created.');
        $this->assertDatabaseMissing('appointments', ['appointment_id' => 'A999']);
    }

    public function test_create_validates_fields(): void
    {
        $this->api()->postJson('/api/records/owners', ['email' => 'not-an-email'])->assertStatus(422)
            ->assertJsonFragment(['The field «Name» is required'])
            ->assertJsonFragment(["Email: invalid email 'not-an-email'"]);
    }

    public function test_appointment_end_must_be_after_its_start(): void
    {
        $patient = $this->makePatient();
        $base = ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-21T10:00', 'status' => 'scheduled'];
        $this->api()->postJson('/api/records/appointments', $base + ['end_time' => '2026-10-21T09:30'])->assertStatus(422)
            ->assertJsonFragment(['«End Time» must be after «start time»']);
        $this->api()->postJson('/api/records/appointments', $base + ['end_time' => '2026-10-21T10:00'])->assertStatus(422);
        $this->api()->postJson('/api/records/appointments', $base + ['end_time' => '2026-10-21T10:30'])->assertCreated();
        $this->api()->postJson('/api/records/appointments', $base)->assertCreated(); // no end: fine
    }

    public function test_reminders_take_whole_numbers_and_at_most_50_years(): void
    {
        $patient = $this->makePatient();
        $base = ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2026-11-01'];
        $this->api()->postJson('/api/records/reminders', $base + ['every_years' => '51'])->assertStatus(422)
            ->assertJsonFragment(['Every (years): must be between 0 and 50']);
        $this->api()->postJson('/api/records/reminders', $base + ['every_days' => '1.5'])->assertStatus(422)
            ->assertJsonFragment(['Every (days): must be a whole number']);
        $this->api()->postJson('/api/records/reminders', $base + ['every_years' => '50', 'every_months' => '1'])->assertStatus(422)
            ->assertJsonFragment(['The repeat interval can be at most 50 years']);

        $this->api()->postJson('/api/records/reminders', $base + ['every_months' => '6', 'every_days' => ''])->assertCreated()
            ->assertJsonPath('data.every_months', 6)->assertJsonPath('data.every_days', 0)->assertJsonPath('data.every_years', 0);
        $this->assertDatabaseCount('notifications', 101); // every 6 months for 50 years

        $this->api()->postJson('/api/records/reminders', $base + ['every_days' => '14', 'occurrences' => '4'])->assertCreated()
            ->assertJsonPath('data.occurrences', 4);
        $this->assertDatabaseCount('notifications', 105);
        $this->api()->postJson('/api/records/reminders', $base + ['every_days' => '1', 'occurrences' => '0'])->assertStatus(422)
            ->assertJsonFragment(['Number of times: must be between 1 and 18263']);
    }

    public function test_phone_numbers_are_stored_as_digits_only(): void
    {
        $this->api()->postJson('/api/records/owners', ['name' => 'Νίκος', 'phone' => '+30 (690) 123-45.67'])->assertCreated()
            ->assertJsonPath('data.phone', '306901234567');
        $this->api()->postJson('/api/records/owners', ['name' => 'Νίκος', 'phone' => '690abc'])->assertStatus(422)
            ->assertJsonFragment(["Phone: invalid phone number '690abc' (digits only)"]);
    }

    public function test_owners_vat_numbers_are_checked_and_unique(): void
    {
        $this->api()->postJson('/api/records/owners', ['name' => 'Νίκος', 'vat_number' => 'EL 094 019 245'])->assertCreated()
            ->assertJsonPath('data.vat_number', '094019245');
        $this->api()->postJson('/api/records/owners', ['name' => 'Ελένη', 'vat_number' => '094019245'])->assertStatus(422)
            ->assertJsonFragment(['Duplicate value: VAT number must be unique.']);
        $this->api()->postJson('/api/records/owners', ['name' => 'Ελένη', 'vat_number' => '123456789'])->assertStatus(422)
            ->assertJsonFragment(["VAT number: invalid VAT number '123456789' (9 digits)"]);
        $this->api()->postJson('/api/records/owners', ['name' => 'Ελένη'])->assertCreated(); // optional
        $this->api()->postJson('/api/records/owners', ['name' => 'Γιώργος'])->assertCreated(); // several owners without one
    }

    public function test_meta_tells_the_form_which_times_to_offer(): void
    {
        $this->api()->getJson('/api/meta')
            ->assertJsonPath('tables.appointments.fields.start_time.hours', [8, 20])
            ->assertJsonPath('tables.appointments.fields.start_time.step', 15)
            ->assertJsonPath('tables.appointments.fields.end_time.after', 'start_time')
            ->assertJsonPath('tables.reminders.fields.every_years.max', 50)
            ->assertJsonPath('tables.owners.fields.phone.type', 'phone')
            ->assertJsonMissingPath('tables.reminders.validator');
    }

    public function test_breed_must_belong_to_species(): void
    {
        $owner = $this->create('owners', ['name' => 'Test']);
        $this->api()->postJson('/api/records/patients', [
            'owner_id' => $owner->owner_id, 'name' => 'Rex', 'species_id' => $this->speciesId('Dog'), 'breed_id' => $this->breedId('Cat', 'Persian'),
        ])->assertStatus(422)->assertJsonFragment(['«Breed» does not belong to the selected «species»']);
    }

    public function test_option_values_accept_codes_and_labels_in_any_language(): void
    {
        $owner = $this->create('owners', ['name' => 'Test']);
        foreach (['Female', 'female', 'Θηλυκό', 'ΘΗΛΥΚΟ'] as $sex) {
            $this->api()->postJson('/api/records/patients', ['owner_id' => $owner->owner_id, 'name' => 'Bella', 'species_id' => $this->speciesId('Cat'), 'sex' => $sex])
                ->assertCreated()->assertJsonPath('data.sex', 'Female');
        }
        $this->api()->postJson('/api/records/patients', ['owner_id' => $owner->owner_id, 'name' => 'X', 'species_id' => $this->speciesId('Cat'), 'sex' => 'Dog'])
            ->assertStatus(422);
    }

    /* ------------------------------------------------------ list & search */

    public function test_list_search_sort_filter_and_paging(): void
    {
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Τεστ', 'status' => 'active']);
        foreach (range(1, 30) as $i) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => sprintf('2026-11-%02d 10:00:00', min($i, 28)),
                'status' => $i % 3 ? 'scheduled' : 'completed', 'reason' => "Visit $i", 'veterinarian_id' => $vet->veterinarian_id]);
        }
        $page = $this->api()->getJson('/api/records/appointments?sort=reason&dir=desc&limit=25')->assertOk();
        $page->assertJsonPath('total', 30)->assertJsonCount(25, 'data')->assertJsonPath('data.0.reason', 'Visit 9');
        $page->assertJsonPath('labels.patient_id.'.$patient->patient_id, 'Λούνα');
        $this->api()->getJson('/api/records/appointments?offset=25&limit=25')->assertJsonCount(5, 'data');

        // Option labels are searchable in both languages; % and _ are literal.
        $this->api()->getJson('/api/records/appointments?q=ολοκληρω')->assertJsonPath('total', 10);
        $this->api()->getJson('/api/records/appointments?q=Completed')->assertJsonPath('total', 10);
        $this->api()->getJson('/api/records/appointments?q=%25')->assertJsonPath('total', 0);
        $this->api()->getJson('/api/records/appointments?patient_id='.$patient->patient_id)->assertJsonPath('total', 30);
        // An animal's list links to none of its records — they are the parts of
        // its card — so it carries no counts either; an owner's list counts the
        // one child it does link to (the Registry's 'related').
        $this->api()->getJson('/api/records/patients')->assertJsonPath('counts', []);
        $this->api()->getJson('/api/records/owners')->assertJsonPath('counts.patients.'.$patient->owner_id, 1);
    }

    /**
     * The two halves of a queue, each asked for in one request [244]: the
     * appointment requests list draws the pending ones above and everything
     * else below, which is one filter naming one code and one naming the other
     * three. The codes are the field's own, so a name that is not is no filter
     * and not a 422 — a filter naming no record never was.
     */
    public function test_a_list_can_be_asked_for_several_codes_of_one_column(): void
    {
        $patient = $this->makePatient();
        $day = now()->addDays(3)->format('Y-m-d');
        foreach (['pending', 'pending', 'booked', 'declined', 'withdrawn'] as $i => $status) {
            $this->create('appointment_requests', ['patient_id' => $patient->patient_id, 'preferred_date' => $day,
                'part_of_day' => 'any', 'urgency' => 'whenever', 'status' => $status, 'reason' => "Ask $i"]);
        }

        $this->api()->getJson('/api/records/appointment_requests?status=pending')->assertOk()->assertJsonPath('total', 2);
        $rest = $this->api()->getJson('/api/records/appointment_requests?status=booked,declined,withdrawn&sort=preferred_date&dir=desc')
            ->assertOk()->assertJsonPath('total', 3);
        $statuses = array_map(fn (array $row) => $row['status'], $rest->json('data'));
        sort($statuses); // all three asked for are there, and nothing else: the day they share decides no order
        $this->assertSame(['booked', 'declined', 'withdrawn'], $statuses);
        // Both halves are the whole list, and an unknown code narrows nothing.
        $this->api()->getJson('/api/records/appointment_requests')->assertJsonPath('total', 5);
        $this->api()->getJson('/api/records/appointment_requests?status=booked,nonsense')->assertJsonPath('total', 5);
    }

    /**
     * «Από … έως …» — what a calendar cannot be asked: a month, and the hours
     * of its last day included. Only for a list read by a date; a list ordered
     * by a name is not narrowed by one, and neither is a day that is no day.
     */
    public function test_a_list_read_by_a_date_is_narrowed_to_a_period(): void
    {
        $patient = $this->makePatient();
        foreach (['2026-10-31 09:00:00', '2026-11-01 00:30:00', '2026-11-30 23:30:00', '2026-12-01 08:00:00'] as $at) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $at,
                'room_id' => $this->roomId(), 'status' => 'scheduled']);
        }
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-15']);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-12-02']);

        // November, with both of its edge hours — half past midnight on the 1st
        // and half past eleven at night on the 30th — and neither neighbour.
        $this->api()->getJson('/api/records/appointments?from=2026-11-01&to=2026-11-30')->assertJsonPath('total', 2);
        // One end alone.
        $this->api()->getJson('/api/records/appointments?from=2026-11-01')->assertJsonPath('total', 3);
        $this->api()->getJson('/api/records/appointments?to=2026-11-30')->assertJsonPath('total', 3);
        // A plain date column, both ends included.
        $this->api()->getJson('/api/records/clinical_history?from=2026-11-01&to=2026-11-30')->assertJsonPath('total', 1);
        // No day at all, and a list ordered by a name: neither is narrowed.
        $this->api()->getJson('/api/records/appointments?from=χθες')->assertJsonPath('total', 4);
        $this->api()->getJson('/api/records/patients?from=2026-11-01&to=2026-11-30')->assertJsonPath('total', 1);
    }

    public function test_owners_are_found_by_phone_however_typed_but_not_by_a_column_the_list_hides(): void
    {
        $this->create('owners', ['name' => 'Μαρία', 'phone' => '306900000001', 'vat_number' => '094019245']);
        $this->create('owners', ['name' => 'Νίκος', 'phone' => '302310555101', 'vat_number' => '090000045']);

        foreach (['306900000001', '690 000 0001', '+30 690-000-0001'] as $q) {
            $this->api()->getJson('/api/records/owners?q='.urlencode($q))->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Μαρία');
        }
        $this->api()->getJson('/api/records/owners?q='.urlencode('2310 555'))->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Νίκος');
        $this->api()->getJson('/api/records/owners?q=30')->assertJsonPath('total', 2);

        // A list searches the columns it draws, and the ΑΦΜ is not one of them: a row
        // whose every column is unlike what was typed reads as a wrong answer. It is
        // on the owner's own card, where it was looked up before it was typed in.
        foreach (['094019245', 'EL 094 019 245', '094.019'] as $q) {
            $this->api()->getJson('/api/records/owners?q='.urlencode($q))->assertJsonPath('total', 0);
        }
        // The code is the exception: its column is drawn on no list, but typing it is
        // how a record is looked up and the answer it gives is never puzzling.
        $this->api()->getJson('/api/records/owners?q=O001')->assertJsonPath('total', 1);
    }

    public function test_future_appointments_can_only_be_scheduled_or_cancelled(): void
    {
        $patient = $this->makePatient();
        $tomorrow = now()->addDay()->format('Y-m-d\T10:00');
        $base = ['patient_id' => $patient->patient_id, 'start_time' => $tomorrow];
        $this->api()->postJson('/api/records/appointments', $base + ['status' => 'completed'])->assertStatus(422)
            ->assertJsonFragment(['«Status» can only be Scheduled / Cancelled while «start time» is in the future']);
        $this->api()->postJson('/api/records/appointments', $base + ['status' => 'no_show'])->assertStatus(422);
        $id = $this->api()->postJson('/api/records/appointments', $base + ['status' => 'cancelled'])->assertCreated()->json('data.appointment_id');
        $this->api()->putJson("/api/records/appointments/$id", $base + ['status' => 'completed'])->assertStatus(422);
        $this->api()->putJson("/api/records/appointments/$id", ['start_time' => now()->subDay()->format('Y-m-d\T10:00')] + $base + ['status' => 'completed'])->assertOk();
        $this->api()->getJson('/api/meta')->assertJsonPath('tables.appointments.fields.status.future.options', ['scheduled', 'cancelled']);
    }

    /**
     * A room booked twice over is saved and said: the answer carries the word
     * beside the message the flash bar shows, and the status is the ordinary one.
     */
    public function test_a_second_booking_of_one_room_is_saved_with_a_warning(): void
    {
        $patient = $this->makePatient();
        $base = ['patient_id' => $patient->patient_id, 'status' => 'scheduled'];
        $this->api()->postJson('/api/records/appointments', $base + ['start_time' => '2026-11-02T10:00', 'end_time' => '2026-11-02T10:30'])
            ->assertCreated()->assertJsonPath('warnings', []);

        // The room is not named: it takes the clinic's first, where the other one is.
        $second = $this->api()->postJson('/api/records/appointments', $base + ['start_time' => '2026-11-02T10:15', 'end_time' => '2026-11-02T11:00'])
            ->assertCreated()
            ->assertJsonPath('data.room_id', 'W001')
            ->assertJsonPath('warnings.0', 'Room «Room 1» is taken 10:00–10:30 (Λούνα).')
            ->json('data.appointment_id');

        // Moved out of the way by an ordinary save: nothing left to say.
        $this->api()->putJson("/api/records/appointments/$second", $base + ['start_time' => '2026-11-02T12:00', 'end_time' => '2026-11-02T12:30'])
            ->assertOk()->assertJsonPath('warnings', []);
    }

    public function test_a_clinic_never_deletes_its_first_room(): void
    {
        $this->api()->getJson('/api/records/rooms')->assertOk()->assertJsonPath('total', 1);
        $refused = 'The first room is the one an appointment is put in when no room is chosen, '
            ."so it can't be deleted. Rename it instead, or delete one of the others.";

        $this->api()->deleteJson('/api/records/rooms/W001')->assertStatus(409)
            ->assertJsonPath('errors.0', $refused);
        $this->assertDatabaseHas('rooms', ['room_id' => 'W001', 'user_id' => $this->user->id]);

        // Renaming it is an ordinary edit; a second room doesn't make the first
        // one deletable — it is the second that goes.
        $this->api()->putJson('/api/records/rooms/W001', ['name' => 'Χειρουργείο'])->assertOk();
        $this->api()->postJson('/api/records/rooms', ['name' => 'Αίθουσα 2'])->assertCreated();
        $this->api()->deleteJson('/api/records/rooms/W001')->assertStatus(409)->assertJsonPath('errors.0', $refused);
        $this->api()->deleteJson('/api/records/rooms/W002')->assertOk();
        $this->assertDatabaseHas('rooms', ['room_id' => 'W001', 'user_id' => $this->user->id]);
        $this->api()->getJson('/api/meta')->assertJsonPath('tables.rooms.keep_first.message', $refused);
        // The warner is a class of ours: never handed to the browser.
        $this->api()->getJson('/api/meta')->assertJsonMissingPath('tables.appointments.warner')
            ->assertJsonPath('tables.appointments.fields.room_id.default_first', true);
    }

    /** Scheduled, whenever it was [249]; what the clinic did with the hour is kept. */
    public function test_appointments_can_be_deleted_only_while_scheduled(): void
    {
        $patient = $this->makePatient();
        $make = fn (string $start, string $status) => $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => $start, 'status' => $status])->appointment_id;
        $upcoming = $make(now()->addHour()->format('Y-m-d H:i:s'), 'scheduled');
        $started = $make(now()->subMinute()->format('Y-m-d H:i:s'), 'scheduled');
        $cancelled = $make(now()->addDay()->format('Y-m-d H:i:s'), 'cancelled');
        $completed = $make(now()->subDay()->format('Y-m-d H:i:s'), 'completed');

        foreach ([$cancelled, $completed] as $id) {
            $this->api()->deleteJson("/api/records/appointments/$id")->assertStatus(409)
                ->assertJsonPath('errors.0', 'Only scheduled appointments can be deleted.');
            $this->assertDatabaseHas('appointments', ['appointment_id' => $id]);
        }
        foreach ([$upcoming, $started] as $id) {
            $this->api()->deleteJson("/api/records/appointments/$id")->assertOk();
            $this->assertDatabaseMissing('appointments', ['appointment_id' => $id]);
        }
        // The rule the browser draws its own button from, and no time half to it.
        $this->api()->getJson('/api/meta')->assertJsonPath('tables.appointments.deletable.status', 'scheduled')
            ->assertJsonMissingPath('tables.appointments.deletable.future');
    }

    public function test_clinical_history_list_shows_and_finds_the_patients_owner(): void
    {
        $luna = $this->makePatient(); // owner Μαρία Παπαδοπούλου
        $other = $this->create('owners', ['name' => 'Νίκος Γεωργίου']);
        $roki = $this->create('patients', ['owner_id' => $other->owner_id, 'name' => 'Ρόκι', 'species_id' => $this->speciesId('Dog')]);
        $this->create('clinical_history', ['patient_id' => $luna->patient_id, 'visit_date' => '2026-10-01']);
        $this->create('clinical_history', ['patient_id' => $roki->patient_id, 'visit_date' => '2026-10-02']);

        $this->api()->getJson('/api/records/clinical_history')
            ->assertJsonPath('labels.patient_id.'.$luna->patient_id, 'Λούνα — Μαρία Παπαδοπούλου')
            ->assertJsonPath('labels.patient_id.'.$roki->patient_id, 'Ρόκι — Νίκος Γεωργίου');
        $this->api()->getJson('/api/records/clinical_history?q=Γεωργίου')->assertJsonPath('total', 1)->assertJsonPath('data.0.patient_id', $roki->patient_id);
        $this->api()->getJson('/api/records/clinical_history?q=παπαδοπουλου')->assertJsonPath('total', 1);
        // Other lists keep the plain name.
        $this->create('appointments', ['patient_id' => $luna->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => 'scheduled']);
        $this->api()->getJson('/api/records/appointments')->assertJsonPath('labels.patient_id.'.$luna->patient_id, 'Λούνα');
    }

    public function test_search_finds_records_by_linked_names(): void
    {
        $luna = $this->makePatient(); // owner Μαρία Παπαδοπούλου
        $other = $this->create('owners', ['name' => 'Νίκος Γεωργίου']);
        $this->create('patients', ['owner_id' => $other->owner_id, 'name' => 'Ρόκι', 'species_id' => $this->speciesId('Dog')]);
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Ιωάννα Μελετίου', 'status' => 'active']);
        $this->create('appointments', ['patient_id' => $luna->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => 'scheduled', 'veterinarian_id' => $vet->veterinarian_id]);

        $this->api()->getJson('/api/records/patients?q=Παπαδοπούλου')->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Λούνα');
        $this->api()->getJson('/api/records/patients?q=παπαδοπουλου')->assertJsonPath('total', 1);
        $this->api()->getJson('/api/records/patients?q=Γεωργίου')->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Ρόκι');
        $this->api()->getJson('/api/records/patients?q=Σκύλος')->assertJsonPath('total', 2);
        $this->api()->getJson('/api/records/appointments?q=Λούνα')->assertJsonPath('total', 1);
        $this->api()->getJson('/api/records/appointments?q=Μελετίου')->assertJsonPath('total', 1);
        $this->api()->getJson('/api/records/patients?q=Κανένας')->assertJsonPath('total', 0);
    }

    public function test_sorting_follows_the_names_and_labels_shown(): void
    {
        $dog = $this->speciesId('Dog');
        foreach (['Ωραιόπουλος', 'Άλφα', 'Μαρία', 'Βήτα'] as $i => $ownerName) {
            $owner = $this->create('owners', ['name' => $ownerName]);
            $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => ['Ζωή', 'Έλλη', 'Άρης', 'Ίρις'][$i], 'species_id' => $dog]);
        }
        $names = fn (string $url) => collect($this->api()->getJson($url)->json('data'))->pluck('name')->all();
        $this->assertSame(['Έλλη', 'Ίρις', 'Άρης', 'Ζωή'], $names('/api/records/patients?sort=owner_id&dir=asc'));
        $this->assertSame(['Ζωή', 'Άρης', 'Ίρις', 'Έλλη'], $names('/api/records/patients?sort=owner_id&dir=desc'));
        $this->assertSame(['Άρης', 'Έλλη', 'Ζωή', 'Ίρις'], $names('/api/records/patients?sort=name&dir=asc'));

        $patient = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'X', 'species_id' => $dog]);
        foreach (['scheduled', 'completed', 'cancelled', 'no_show'] as $status) {
            $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => $status]);
        }
        $statuses = fn (string $locale) => collect($this->api()->getJson('/api/records/appointments?sort=status&dir=asc', ['X-Locale' => $locale])->json('data'))->pluck('status')->all();
        $this->assertSame(['cancelled', 'no_show', 'completed', 'scheduled'], $statuses('el')); // Ακυρώθηκε, Δεν προσήλθε, Ολοκληρώθηκε, Προγραμματισμένο
        $this->assertSame(['cancelled', 'completed', 'no_show', 'scheduled'], $statuses('en'));
    }

    /**
     * The box a payment picks its entry from is answered in the language the
     * request asks in: the books name their own entries (the Registry's
     * 'describer'), so the same entry is «Επίσκεψη …» to one reader and
     * «Visit …» to another, while the pet's name is the clinic's data and is
     * never translated. The app asks again when the flag changes
     * (frontend/src/app/core/meta.ts clears the lists it had cached).
     */
    public function test_the_entries_dropdown_answers_in_the_language_asked_for(): void
    {
        $patient = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-03']);
        $this->api()->postJson('/api/records/charges', ['record_id' => $visit->record_id,
            'description' => 'Examination', 'quantity' => 1, 'price' => '30.00', 'vat_rate' => 0])->assertCreated();

        $labels = function (string $locale) {
            // One request's worth of app: RecordService is scoped and keeps a
            // dropdown's labels for the request it was asked in, which is one
            // language long (the app drops them when the flag changes).
            $this->app->forgetScopedInstances();

            return collect($this->api()->getJson('/api/records/ledger_entries/options',
                ['X-Locale' => $locale])->json('data'))->pluck('label')->all();
        };

        $this->assertSame(['Επίσκεψη 2026-11-03 — Λούνα'], $labels('el'));
        $this->assertSame(['Visit 2026-11-03 — Λούνα'], $labels('en'));
        $this->assertSame(['Visita 2026-11-03 — Λούνα'], $labels('it'));
        $this->assertSame(['Visita 2026-11-03 — Λούνα'], $labels('es'));
    }

    public function test_hostile_query_parameters_are_harmless(): void
    {
        $this->makePatient();
        // Not a column of the table, so not used as one: the list falls back to the
        // order the table carries itself (patients by name), as if nothing was asked.
        $this->api()->getJson('/api/records/patients?sort=name`;DROP TABLE patients;--&dir=asc;DROP')->assertOk()->assertJsonPath('options.sort', 'name');
        $this->api()->getJson('/api/records/patients?q[]=x&sort[]=y&owner_id[]=z')->assertOk()->assertJsonPath('total', 1);
        $this->api()->getJson("/api/records/patients?q=' OR 1=1 --")->assertOk()->assertJsonPath('total', 0);
        $this->api()->getJson('/api/records/users')->assertNotFound(); // not a Registry table
        $this->assertDatabaseCount('patients', 1);
    }

    /* ------------------------------------------- show, update, delete */

    public function test_show_returns_the_record_with_linked_names(): void
    {
        $patient = $this->makePatient();
        $this->api()->getJson('/api/records/patients/'.$patient->patient_id)->assertOk()
            ->assertJsonPath('data.name', 'Λούνα')->assertJsonPath('labels.owner_id.'.$patient->owner_id, 'Μαρία Παπαδοπούλου');
    }

    /**
     * ?children=1: how many records hang off this one, per table — the numbers
     * a card's folding headlines are written from, so that a part nobody has
     * opened still says how much is in it without its list being loaded.
     * Without the flag the route answers the row alone, which is what the
     * background «has this address been confirmed yet?» question wants.
     */
    public function test_show_counts_the_children_when_it_is_asked_to(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => 'scheduled']);
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-03 10:00:00', 'status' => 'cancelled']);
        $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-02']);

        $this->api()->getJson('/api/records/patients/'.$patient->patient_id.'?children=1')->assertOk()
            // Every appointment, the cancelled one too: this is how many rows the
            // list holds, not how much work there is (the dashboard's day figure).
            ->assertJsonPath('children.appointments', 2)
            ->assertJsonPath('children.clinical_history', 1)
            // A child with nothing in it is counted all the same, or its headline
            // would have no number where every other one has one.
            ->assertJsonPath('children.reminders', 0)
            ->assertJsonPath('children.prescriptions', 0);

        $this->api()->getJson('/api/records/patients/'.$patient->patient_id)->assertOk()->assertJsonMissingPath('children');
    }

    /** Another clinic's records are nobody's children: the counts go through the tenant like every other read. */
    public function test_the_counts_are_this_clinics_own(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-11-02 10:00:00', 'status' => 'scheduled']);
        $this->otherClinic();

        $this->api()->getJson('/api/records/patients/'.$patient->patient_id.'?children=1')->assertOk()
            ->assertJsonPath('children.appointments', 1);
    }

    public function test_update_keeps_the_id_and_validates(): void
    {
        $patient = $this->makePatient();
        $this->api()->putJson('/api/records/patients/'.$patient->patient_id, [
            'patient_id' => 'P999', 'owner_id' => $patient->owner_id, 'name' => 'Luna II', 'species_id' => $patient->species_id,
        ])->assertOk()->assertJsonPath('data.patient_id', $patient->patient_id)->assertJsonPath('data.name', 'Luna II');
        $this->api()->putJson('/api/records/patients/'.$patient->patient_id, ['name' => ''])->assertStatus(422);
        $this->api()->putJson('/api/records/patients/P404', ['name' => 'x'])->assertNotFound();
    }

    /**
     * Deleting an owner takes their pets, those pets' reminders (with the dated
     * rows under them) and their files — and leaves what the clinic **did**: the
     * appointment and the visit stand, each under the name it kept of the pet
     * (the Registry's 'keeps_name'), which the delete prompt no longer offers to
     * delete either.
     */
    public function test_deleting_an_owner_deletes_their_pets_but_not_what_was_done_for_them(): void
    {
        Storage::fake('local');
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Δρ. Α', 'status' => 'active']);
        $past = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2020-01-01 10:00:00', 'status' => 'completed', 'veterinarian_id' => $vet->veterinarian_id]);
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'appointment_id' => $past->appointment_id, 'visit_date' => '2020-01-01']);
        $this->api()->postJson('/api/records/reminders', ['patient_id' => $patient->patient_id, 'title' => 'Εμβόλιο', 'start_date' => '2030-01-01'])->assertCreated();
        $file = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($file, "%PDF-1.4\n%%EOF\n");
        $this->api()->post("/api/patients/$patient->patient_id/attachments", ['file' => new UploadedFile($file, 'lab.pdf', null, null, true), 'kind' => 'lab'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertCount(1, Storage::disk('local')->allFiles('attachments'));

        $this->api()->getJson("/api/records/owners/$patient->owner_id/delete-preview")->assertOk()
            ->assertJsonPath('counts', ['patients' => 1, 'reminders' => 1])
            ->assertJsonPath('files', 1);
        $this->api()->deleteJson("/api/records/owners/$patient->owner_id")->assertOk()->assertJsonPath('message', 'Owner deleted.');

        foreach (['owners', 'patients', 'reminders', 'notifications', 'attachments'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'), 'the stored file is removed too');
        // What was done stands, under the pet's name and its owner's.
        foreach (['appointments' => $past->appointment_id, 'clinical_history' => $visit->record_id] as $table => $id) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, [Registry::get($table)['pk'] => $id, 'patient_id' => null,
                'patient_name' => 'Λούνα — Μαρία Παπαδοπούλου']);
        }
        $this->assertDatabaseHas('veterinarians', ['veterinarian_id' => $vet->veterinarian_id]); // only what belongs to the owner
        $this->api()->deleteJson('/api/records/owners/'.$patient->owner_id)->assertNotFound();
    }

    public function test_a_history_entry_only_loses_its_link_when_its_appointment_goes(): void
    {
        $patient = $this->makePatient();
        $future = $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled']);
        $entry = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'appointment_id' => $future->appointment_id, 'visit_date' => '2026-10-01']);
        $this->api()->getJson("/api/records/appointments/$future->appointment_id/delete-preview")->assertJsonPath('counts', [])->assertJsonPath('files', 0);
        $this->api()->deleteJson("/api/records/appointments/$future->appointment_id")->assertOk();
        $this->assertDatabaseHas('clinical_history', ['record_id' => $entry->record_id, 'appointment_id' => null]);
    }

    /* ------------------------------------------------------------ options */

    public function test_options_tell_namesakes_apart_and_carry_owner_and_parent(): void
    {
        $patient = $this->makePatient();
        $this->create('owners', ['name' => 'Φωτεινή Βλάχου', 'phone' => '111']);
        $this->create('owners', ['name' => 'Φωτεινή Βλάχου', 'phone' => '222']);
        $labels = collect($this->api()->getJson('/api/records/owners/options')->json('data'))->pluck('label');
        $this->assertContains('Φωτεινή Βλάχου (111)', $labels);
        $this->assertContains('Φωτεινή Βλάχου (222)', $labels);
        // And an owner with no namesake carries their phone just the same: it is
        // what the clinic picks them by, so the box can't show it on some rows only.
        $this->assertContains('Μαρία Παπαδοπούλου (306900000001)', $labels);

        // A patient's own option names the owner plainly; the phone is under it.
        $option = collect($this->api()->getJson('/api/records/patients/options')->json('data'))->firstWhere('id', $patient->patient_id);
        $this->assertSame('Λούνα — Μαρία Παπαδοπούλου', $option['label']);
        $this->assertSame(['id' => $patient->owner_id, 'table' => 'owners', 'label' => 'Μαρία Παπαδοπούλου', 'contact' => ['306900000001', 'maria@example.com']], $option['info']);

        $breed = collect($this->api()->getJson('/api/records/breeds/options')->json('data'))->firstWhere('id', $this->breedId('Cat', 'Persian'));
        $this->assertSame($this->speciesId('Cat'), $breed['parent']);
    }
}
