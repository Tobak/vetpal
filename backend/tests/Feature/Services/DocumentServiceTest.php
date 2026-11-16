<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\DocumentService;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->documents = app(DocumentService::class);
    }

    public function test_the_statements_name_the_owner_and_every_animal_they_have(): void
    {
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000001',
            'address' => 'Ιθάκης 3', 'municipality' => 'Αθήνα', 'postal_code' => '11253', 'vat_number' => '094014249']);
        $dog = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog'), 'breed_id' => $this->breedId('Dog', 'Labrador'),
            'sex' => 'Female', 'date_of_birth' => '2022-04-01', 'microchip' => '941000012345678']);
        $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Μίλο',
            'species_id' => $this->speciesId('Cat')]);
        // Another owner's animal is on nobody else's statement.
        $this->makePatient();

        $sheet = $this->documents->consent($owner->owner_id, $this->user);

        $this->assertSame('Μαρία Παπαδοπούλου', $sheet['owner']['name']);
        $this->assertSame('094014249', $sheet['owner']['vat_number']);
        $this->assertSame(['Λούνα', 'Μίλο'], array_column($sheet['patients'], 'name'));
        $pet = $sheet['patients'][0];
        $this->assertSame($dog->patient_id, $pet['patient_id']);
        $this->assertSame('Σκύλος', $pet['species']);
        $this->assertSame('Λαμπραντόρ', $pet['breed']);
        $this->assertSame('941000012345678', $pet['microchip']);
        // The letterhead is the clinic's own row, and nothing of the owner's
        // row that a sheet they sign has no business carrying.
        $this->assertSame($this->user->email, $sheet['practice']['email']);
        $this->assertArrayNotHasKey('email_confirmed_as', $sheet['owner']);
        $this->assertArrayNotHasKey('user_id', $sheet['owner']);
    }

    public function test_an_owner_with_no_animals_still_has_statements_to_sign(): void
    {
        $owner = $this->create('owners', ['name' => 'Νέος Πελάτης']);

        $this->assertSame([], $this->documents->consent($owner->owner_id, $this->user)['patients']);
    }

    public function test_an_owner_of_another_clinic_is_not_found(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id,
            fn () => $this->create('owners', ['name' => 'Άλλος Πελάτης'])->owner_id);

        $this->expectException(RecordException::class);
        $this->documents->consent($theirs, $this->user);
    }

    public function test_a_history_is_the_animal_and_everything_that_was_done_to_it(): void
    {
        $patient = $this->makePatient(['date_of_birth' => '2021-03-05', 'microchip' => '941000012345678',
            'sterilized' => 'yes', 'sterilized_on' => '2022-05-05', 'rabies_vaccinated_on' => '2026-01-10']);
        $old = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-09-01',
            'complaint' => 'Χωλότητα', 'diagnosis' => 'Θλάση', 'treatment' => 'Ανάπαυση', 'notes' => 'Ο ιδιοκτήτης ανησυχεί']);
        $new = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-11-10',
            'weight_kg' => '24.50', 'complaint' => 'Εμβολιασμός']);
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Παπαδοπούλου', 'status' => 'active',
            'license_number' => 'ΓΕΩΤΕΕ 12345']);
        $this->create('medications', ['patient_id' => $patient->patient_id, 'drug' => 'Αμοξικιλλίνη 250 mg',
            'dose' => '1 δισκίο', 'frequency' => 'ανά 12 ώρες', 'route' => 'oral', 'start_date' => '2026-11-10',
            'record_id' => $new->record_id]);
        $stay = $this->create('hospitalizations', ['patient_id' => $patient->patient_id, 'reason' => 'Μετά από χειρουργείο',
            'admitted_at' => '2026-11-10 18:00:00', 'status' => 'discharged', 'discharged_at' => '2026-11-12 10:00:00',
            'veterinarian_id' => $vet->veterinarian_id, 'record_id' => $new->record_id]);
        $prescription = $this->create('prescriptions', ['patient_id' => $patient->patient_id,
            'veterinarian_id' => $vet->veterinarian_id, 'issued_on' => '2026-11-10']);
        $this->create('prescription_items', ['prescription_id' => $prescription->prescription_id,
            'medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'days' => 7]);

        $sheet = $this->documents->history($patient->patient_id, $this->user);

        $this->assertSame('Λούνα', $sheet['patient']['name']);
        $this->assertSame('Μαρία Παπαδοπούλου', $sheet['patient']['owner']);
        $this->assertSame('Σκύλος', $sheet['patient']['species']);
        $this->assertSame('2026-01-10', substr((string) $sheet['patient']['rabies_vaccinated_on'], 0, 10));
        // Newest first, in every part: that is the order the animal's own card
        // and lists read them in.
        $this->assertSame([$new->record_id, $old->record_id], array_column($sheet['visits'], 'record_id'));
        $this->assertSame('Ο ιδιοκτήτης ανησυχεί', $sheet['visits'][1]['notes']);
        $this->assertSame($stay->stay_id, $sheet['stays'][0]['stay_id']);
        $this->assertSame('Ελένη Παπαδοπούλου', $sheet['stays'][0]['vet']);
        $this->assertSame('Αμοξικιλλίνη 250 mg', $sheet['medications'][0]['drug']);
        $this->assertSame('Ελένη Παπαδοπούλου', $sheet['prescriptions'][0]['vet']);
        $this->assertSame(['Αμοξικιλλίνη'], array_column($sheet['prescriptions'][0]['medicines'], 'medicine'));
        $this->assertSame([], $sheet['cut']);
    }

    public function test_a_history_prints_what_a_deleted_vet_or_cage_left_behind(): void
    {
        $patient = $this->makePatient();
        $vet = $this->create('veterinarians', ['name' => 'Ελένη Παπαδοπούλου', 'status' => 'active']);
        $cage = $this->create('cages', ['name' => 'Κλουβί 3', 'kind' => 'cage']);
        $this->create('hospitalizations', ['patient_id' => $patient->patient_id, 'reason' => 'Παρακολούθηση',
            'admitted_at' => '2026-11-10 18:00:00', 'status' => 'in', 'veterinarian_id' => $vet->veterinarian_id,
            'cage_id' => $cage->cage_id]);
        $records = app(RecordService::class);
        $records->delete('veterinarians', $vet->veterinarian_id);
        $records->delete('cages', $cage->cage_id);

        $stay = $this->documents->history($patient->patient_id, $this->user)['stays'][0];

        // The link is cleared and the name it kept is what the sheet prints
        // (the Registry's 'keeps_name'), so a stay goes on saying who was
        // looking after the animal and where it was.
        $this->assertNull($stay['vet']);
        $this->assertSame('Ελένη Παπαδοπούλου', $stay['veterinarian_name']);
        $this->assertNull($stay['cage']);
        $this->assertSame('Κλουβί 3', $stay['cage_name']);
    }

    public function test_an_animal_of_another_clinic_is_not_found(): void
    {
        $other = $this->otherClinic();
        $theirs = Tenant::act($other->id, fn () => $this->makePatient()->patient_id);

        $this->expectException(RecordException::class);
        $this->documents->history($theirs, $this->user);
    }
}
