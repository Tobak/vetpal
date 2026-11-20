<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\AttachmentService;
use App\Services\PortalAccountService;
use App\Services\PortalService;
use App\Support\PortalOwner;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesDicom;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/**
 * The payloads an owner's portal pages are drawn from, against a real
 * database: what is in them, and what is deliberately not — a cancelled
 * appointment, a visit's own notes, a file nobody shared.
 */
class PortalServiceTest extends TestCase
{
    use CreatesClinicRecords, MakesDicom, MakesUploads, RefreshDatabase;

    private const EMAIL = 'maria@example.com';

    private PortalService $portal;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->portal = app(PortalService::class);
        $this->seedClinic();
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => self::EMAIL]);
        $this->pet = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog'), 'breed_id' => $this->breedId('Dog', 'Mixed'),
            'sex' => 'Female', 'date_of_birth' => '2021-04-12']);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    private function who(): PortalOwner
    {
        return app(PortalAccountService::class)->who($this->portalUser(self::EMAIL));
    }

    public function test_the_first_page_names_the_pet_its_breed_and_its_practice(): void
    {
        // How to reach the practice, from its letterhead; an empty column is null.
        $this->user->forceFill(['phone' => '2101234567', 'address' => 'Οδός 1', 'town' => '', 'postal_code' => '11111'])->save();

        $home = $this->portal->home($this->who());

        $this->assertSame('Λούνα', $home['pets'][0]['name']);
        // What the animal is, in the owner's own language [294]: the reference
        // species and breeds carry an English name beside the stored one, and
        // these tests read English. Everything else here is the clinic's word.
        $this->assertSame('Dog', $home['pets'][0]['species']);
        $this->assertSame('Mixed', $home['pets'][0]['breed']);

        app()->setLocale('el');
        $greek = $this->portal->home($this->who());
        $this->assertSame('Σκύλος', $greek['pets'][0]['species']);
        $this->assertSame('Ημίαιμο', $greek['pets'][0]['breed']);
        app()->setLocale('en');
        $this->assertSame('2021-04-12', $home['pets'][0]['date_of_birth']);
        $this->assertNull($home['pets'][0]['photo_id']);
        $this->assertSame([['id' => (int) $this->user->id, 'name' => $this->user->name,
            'email' => (string) $this->user->email, 'phone' => '2101234567', 'address' => 'Οδός 1',
            'town' => null, 'postal_code' => '11111']], $home['clinics']);
    }

    public function test_a_photo_is_found_once_the_clinic_has_one(): void
    {
        $id = app(AttachmentService::class)->setPhoto($this->pet->patient_id, $this->png(200, 200))['id'];

        $this->assertSame($id, $this->portal->home($this->who())['pets'][0]['photo_id']);
        $this->assertSame('image/jpeg', $this->portal->petPhoto($this->who(), (int) $this->user->id, $this->pet->patient_id)['mime']);
    }

    public function test_a_visits_own_notes_are_not_in_the_payload(): void
    {
        $this->create('clinical_history', ['patient_id' => $this->pet->patient_id, 'visit_date' => '2026-10-20',
            'complaint' => 'Βήχας', 'diagnosis' => 'Κρυολόγημα', 'treatment' => 'Ξεκούραση',
            'notes' => 'Ο ιδιοκτήτης δεν συνεργάζεται', 'weight_kg' => '12.50']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertSame(['clinic_id', 'id', 'patient_id', 'patient', 'visit_date', 'weight_kg',
            'complaint', 'diagnosis', 'treatment'], array_keys($page['visits'][0]));
        $this->assertSame('12.50', $page['visits'][0]['weight_kg']);
        $this->assertStringNotContainsString('συνεργάζεται', json_encode($page, JSON_UNESCAPED_UNICODE));
    }

    /**
     * The prescriptions written for their animal, each with its medicines: the
     * one thing in the portal an owner is not merely shown but entitled to
     * hold. What the clinic wrote to itself is not in it, as a visit's notes
     * are not, and a prescription naming no medicine yet is left out.
     */
    public function test_a_prescription_is_read_with_its_medicines_and_without_the_clinics_notes(): void
    {
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Παπαδοπούλου', 'status' => 'active']);
        $prescription = $this->create('prescriptions', ['patient_id' => $this->pet->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15', 'valid_until' => '2026-11-20',
            'notes' => 'Ο ιδιοκτήτης δεν συνεργάζεται']);
        $this->create('prescription_items', ['prescription_id' => $prescription->prescription_id,
            'medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'dose' => '1 δισκίο', 'frequency' => 'ανά 12 ώρες',
            'route' => 'oral', 'days' => 7, 'warnings' => 'Με τροφή', 'antimicrobial' => 'yes',
            'notes' => 'παρακολούθηση ήπατος']);
        // Begun and left without a medicine: there is nothing of it to read.
        $this->create('prescriptions', ['patient_id' => $this->pet->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-10']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertCount(1, $page['prescriptions']);
        $read = $page['prescriptions'][0];
        $this->assertSame(['clinic_id', 'id', 'patient_id', 'patient', 'issued_on', 'valid_until',
            'cascade_use', 'vet', 'medicines'], array_keys($read));
        $this->assertSame('2026-11-20', $read['valid_until']);
        $this->assertSame('Ελένη Παπαδοπούλου', $read['vet']);
        $this->assertSame(['id', 'medicine', 'form', 'strength', 'quantity', 'dose', 'frequency',
            'route', 'days', 'warnings', 'withdrawal_period'], array_keys($read['medicines'][0]));
        $this->assertSame('Αμοξικιλλίνη', $read['medicines'][0]['medicine']);
        $this->assertSame('Με τροφή', $read['medicines'][0]['warnings']);
        $this->assertSame(7, $read['medicines'][0]['days']);
        // Neither the prescription's notes nor the medicine's reach the owner.
        $said = json_encode($page, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('συνεργάζεται', $said);
        $this->assertStringNotContainsString('παρακολούθηση', $said);
    }

    public function test_another_clients_prescription_is_not_theirs_to_read(): void
    {
        $other = $this->create('owners', ['name' => 'Κώστας Δήμου', 'email' => 'kostas@example.com']);
        $theirPet = $this->create('patients', ['owner_id' => $other->owner_id, 'name' => 'Ρεξ',
            'species_id' => $this->speciesId('Dog')]);
        $vet = $this->create('veterinarians', ['name' => 'Ελένη', 'status' => 'active']);
        $theirs = $this->create('prescriptions', ['patient_id' => $theirPet->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-15']);
        $this->create('prescription_items', ['prescription_id' => $theirs->prescription_id, 'medicine' => 'Κεφαλεξίνη']);

        // Their own pet's page carries none of it…
        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);
        $this->assertSame([], $page['prescriptions']);
        $this->assertStringNotContainsString('Κεφαλεξίνη', json_encode($page, JSON_UNESCAPED_UNICODE));

        // …and the other client's pet is not a page they can open at all.
        try {
            $this->portal->petPage($this->who(), (int) $this->user->id, $theirPet->patient_id);
            $this->fail('another client’s pet was read');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_a_file_is_in_the_portal_only_once_it_is_shared(): void
    {
        $attachments = app(AttachmentService::class);
        $id = $attachments->upload($this->pet->patient_id, $this->pdf('Αιματολογικές.pdf'), 'lab')['id'];

        $this->assertSame([], $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files']);
        try {
            $this->portal->sharedFile($this->who(), $id);
            $this->fail('a file nobody shared was handed over');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }

        $attachments->share($this->pet->patient_id, [$id], true, (int) $this->user->id);

        $files = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files'];
        $this->assertCount(1, $files);
        $this->assertSame('Αιματολογικές', $files[0]['title']);
        $this->assertSame('application/pdf', $this->portal->sharedFile($this->who(), $id)['mime']);
    }

    /**
     * A DICOM study is one line of the list and many images, so the payload
     * carries what groups them — and the cap counts images, not documents,
     * or a study of 161 would arrive as a third of itself and the row would
     * say so.
     */
    public function test_a_shared_study_arrives_whole_with_what_puts_it_in_one_row(): void
    {
        $attachments = app(AttachmentService::class);
        $ids = [];
        foreach ([1, 2, 3] as $instance) {
            $ids[] = $attachments->upload($this->pet->patient_id,
                $this->upload("IM0000$instance", $this->dicom(['instance_number' => (string) $instance, 'modality' => 'CT'])), 'imaging')['id'];
        }
        $attachments->share($this->pet->patient_id, $ids, true, (int) $this->user->id);

        $files = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files'];

        $this->assertCount(3, $files, 'every image of the study, not one row');
        $uids = array_unique(array_column($files, 'study_uid'));
        $this->assertCount(1, $uids);
        $this->assertNotNull($uids[0]);
        // Every image, with its place in the series. The payload is a file list
        // like any other (newest first); putting a study's images in reading
        // order is the browser's own doing (frontend shared/file-rows.ts).
        $instances = array_column($files, 'instance_number');
        sort($instances);
        $this->assertSame([1, 2, 3], $instances);
        $this->assertSame('CT', $files[0]['modality']);
        // And the names of the kinds, in English for the browser to translate.
        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);
        $this->assertSame(AttachmentService::KINDS, $page['kinds']);
    }

    public function test_the_pets_own_photo_is_not_a_shared_file(): void
    {
        app(AttachmentService::class)->setPhoto($this->pet->patient_id, $this->png(200, 200));

        $this->assertSame([], $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['files']);
    }

    public function test_a_cancelled_appointment_is_left_out_of_both_lists(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'cancelled']);
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->subDay()->format('Y-m-d 10:00:00'), 'status' => 'cancelled']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertSame([], $page['appointments']);
        $this->assertSame([], $page['past_appointments']);
    }

    public function test_a_room_is_never_in_an_appointment_the_owner_reads(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        $this->create('appointments', ['patient_id' => $this->pet->patient_id, 'room_id' => $this->roomId(),
            'start_time' => now()->addDay()->format('Y-m-d 10:00:00'), 'status' => 'scheduled']);

        $ahead = $this->portal->home($this->who())['appointments'][0];

        $this->assertArrayNotHasKey('room_id', $ahead);
        $this->assertStringNotContainsString('room', json_encode($ahead));
    }

    /**
     * In hospital now [367]: the pet's page and the first page both say so,
     * with what the owner is told to expect — and never the ward's standing
     * orders or the clinic's own notes. Once it has gone home, neither does.
     */
    public function test_a_pet_in_hospital_says_so_without_the_wards_orders(): void
    {
        $stay = $this->create('hospitalizations', ['patient_id' => $this->pet->patient_id, 'reason' => 'Γαστρεντερίτιδα',
            'admitted_at' => '2026-11-18 21:30:00', 'status' => 'in', 'expected_discharge' => '2026-11-21',
            'instructions' => 'Νηστεία ως το πρωί', 'notes' => 'Ανήσυχος ιδιοκτήτης']);

        $pet = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id)['pet'];
        $home = $this->portal->home($this->who())['pets'][0];

        $this->assertSame('Γαστρεντερίτιδα', $pet['in_hospital']['reason']);
        $this->assertSame('2026-11-21', $pet['in_hospital']['expected_discharge']);
        $this->assertSame($pet['in_hospital'], $home['in_hospital']);
        $this->assertStringNotContainsString('Νηστεία', json_encode($pet, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Ανήσυχος', json_encode($pet, JSON_UNESCAPED_UNICODE));

        DB::table('hospitalizations')->where('stay_id', $stay->stay_id)
            ->update(['status' => 'discharged', 'discharged_at' => '2026-11-20 12:00:00']);

        $this->assertNull($this->portal->home($this->who())['pets'][0]['in_hospital']);
    }

    public function test_a_clinic_they_are_no_client_of_is_a_404(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act((int) $other->id, function () {
            $owner = $this->create('owners', ['name' => 'Κάποιος', 'email' => 'someone@example.com']);

            return $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Ρεξ',
                'species_id' => $this->speciesId('Dog')]);
        });

        $this->expectException(RecordException::class);
        $this->portal->petPage($this->who(), (int) $other->id, $theirs->patient_id);
    }

    /**
     * What the animal is taking **at home right now**, on its own page: the
     * same question the clinic's card asks — started by today, and either no
     * end or an end still to come — so the two never disagree about what is
     * being given this evening.
     *
     * What the clinic wrote to itself about it is not in the payload, as a
     * visit's notes are not, and neither is the visit the medication came off.
     */
    public function test_the_page_carries_what_the_animal_is_taking_today_and_nothing_else(): void
    {
        $this->travelTo('2026-11-16 09:00:00');
        $med = fn (array $over) => $this->create('medications', $over + [
            'patient_id' => $this->pet->patient_id, 'drug' => 'Αμοξικιλλίνη 250 mg',
            'dose' => '1 δισκίο', 'frequency' => 'ανά 12 ώρες', 'route' => 'oral',
            'start_date' => '2026-11-10', 'notes' => 'Ο ιδιοκτήτης ξεχνά τις δόσεις',
        ]);
        $running = $med(['end_date' => '2026-11-20']);
        $open = $med(['drug' => 'Μελοξικάμη', 'start_date' => '2026-11-16', 'end_date' => null]);
        // Over yesterday, and not begun yet: neither is being given tonight.
        $med(['drug' => 'Ομεπραζόλη', 'end_date' => '2026-11-15']);
        $med(['drug' => 'Γκαβαπεντίνη', 'start_date' => '2026-11-17', 'end_date' => null]);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        // Newest first, as the clinic's own card lists them.
        $this->assertSame([$open->medication_id, $running->medication_id], array_column($page['medications'], 'id'));
        $this->assertSame(['clinic_id', 'id', 'patient_id', 'drug', 'dose', 'frequency', 'route',
            'start_date', 'end_date'], array_keys($page['medications'][0]));
        $this->assertSame('Αμοξικιλλίνη 250 mg', $page['medications'][1]['drug']);
        $this->assertSame('ανά 12 ώρες', $page['medications'][1]['frequency']);
        $this->assertSame('2026-11-20', $page['medications'][1]['end_date']);
        $this->assertNull($page['medications'][0]['end_date']);
        $this->assertStringNotContainsString('ξεχνά', json_encode($page, JSON_UNESCAPED_UNICODE));
    }

    /** And never another client's, which is the rule every portal read follows. */
    public function test_another_clients_medication_is_not_on_their_pets_page(): void
    {
        $this->travelTo('2026-11-16 09:00:00');
        $this->create('medications', ['patient_id' => $this->pet->patient_id, 'drug' => 'Δική τους',
            'start_date' => '2026-11-10']);
        $other = $this->create('patients', ['owner_id' => $this->create('owners', ['name' => 'Άλλος',
            'email' => 'other@example.com'])->owner_id, 'name' => 'Ρεξ', 'species_id' => $this->speciesId('Dog')]);
        $this->create('medications', ['patient_id' => $other->patient_id, 'drug' => 'Ξένη αγωγή',
            'start_date' => '2026-11-10']);

        $page = $this->portal->petPage($this->who(), (int) $this->user->id, $this->pet->patient_id);

        $this->assertSame(['Δική τους'], array_column($page['medications'], 'drug'));
    }
}
