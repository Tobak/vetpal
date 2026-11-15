<?php

namespace Tests\Feature\Repositories;

use App\Repositories\PrescriptionRepository;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class PrescriptionRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private PrescriptionRepository $repo;

    private string $prescription;

    private string $vet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->repo = app(PrescriptionRepository::class);
        $records = app(RecordService::class);
        $patient = $this->makePatient(['microchip' => '900000000000001',
            'breed_id' => $this->breedId('Dog', 'Labrador'), 'sex' => 'Female', 'date_of_birth' => '2022-05-01']);
        $this->vet = $records->create('veterinarians',
            ['name' => 'Ελένη Παπαδοπούλου', 'license_number' => 'ΓΕΩΤΕΕ 12345', 'status' => 'active'])['id'];
        $this->prescription = $records->create('prescriptions',
            ['patient_id' => $patient->patient_id, 'veterinarian_id' => $this->vet, 'issued_on' => '2026-11-15'])['id'];
        $records->create('prescription_items',
            ['prescription_id' => $this->prescription, 'medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']);
        $records->create('prescription_items',
            ['prescription_id' => $this->prescription, 'medicine' => 'Μελοξικάμη']);
    }

    public function test_items_reads_the_prescriptions_own_medicines_in_order(): void
    {
        $items = $this->repo->items($this->prescription);

        $this->assertSame(['Αμοξικιλλίνη', 'Μελοξικάμη'], array_column($items, 'medicine'));
        $this->assertSame([], $this->repo->items('Q999'));
    }

    public function test_has_antimicrobial_answers_for_this_prescription_alone(): void
    {
        $plain = app(RecordService::class)->create('prescriptions',
            ['patient_id' => $this->makePatient()->patient_id, 'veterinarian_id' => $this->vet, 'issued_on' => '2026-11-15'])['id'];
        app(RecordService::class)->create('prescription_items', ['prescription_id' => $plain, 'medicine' => 'Μελοξικάμη']);

        $this->assertTrue($this->repo->hasAntimicrobial($this->prescription));
        $this->assertFalse($this->repo->hasAntimicrobial($plain));
    }

    public function test_the_document_carries_the_animal_its_owner_and_the_vet(): void
    {
        $document = $this->repo->document($this->prescription);

        $this->assertSame('Λούνα', $document->patient);
        // The names as the clinic reads them, which is what the sheet prints:
        // the species and breed lists are seeded in Greek with an English name
        // beside them (database/data/reference_data.php).
        $this->assertSame('Σκύλος', $document->species);
        $this->assertSame('Λαμπραντόρ', $document->breed);
        $this->assertSame('900000000000001', $document->microchip);
        $this->assertSame('Μαρία Παπαδοπούλου', $document->owner);
        $this->assertSame('Ελένη Παπαδοπούλου', $document->vet);
        $this->assertSame('ΓΕΩΤΕΕ 12345', $document->vet_license_number);
    }

    public function test_the_document_still_reads_once_the_pet_is_deleted(): void
    {
        $patient = Tenant::table('prescriptions')->where('prescription_id', $this->prescription)->value('patient_id');
        app(RecordService::class)->delete('patients', $patient);

        $document = $this->repo->document($this->prescription);

        $this->assertNotNull($document, 'the prescription stopped being readable');
        $this->assertNull($document->patient);
        $this->assertStringContainsString('Λούνα', (string) $document->patient_name);
    }

    public function test_another_clinic_reads_none_of_it(): void
    {
        $other = $this->otherClinic();

        Tenant::act($other->id, function () {
            $this->assertNull($this->repo->document($this->prescription));
            $this->assertSame([], $this->repo->items($this->prescription));
            $this->assertFalse($this->repo->hasAntimicrobial($this->prescription));
        });
    }
}
