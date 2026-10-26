<?php

namespace Tests\Feature\Repositories;

use App\Repositories\AttachmentRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class AttachmentRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private function row(string $patientId, string $kind, ?string $date, string $path, ?string $recordId = null): array
    {
        return ['patient_id' => $patientId, 'record_id' => $recordId, 'kind' => $kind, 'title' => $path, 'document_date' => $date,
            'original_name' => "$path.pdf", 'mime' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('0', 64), 'path' => $path];
    }

    public function test_rows_by_patient_newest_document_first(): void
    {
        $this->seedClinic();
        $patient = $this->makePatient();
        $visit = $this->create('clinical_history', ['patient_id' => $patient->patient_id, 'visit_date' => '2026-10-01']);
        $repo = new AttachmentRepository;
        $old = $repo->insert($this->row($patient->patient_id, 'lab', '2026-09-01', 'a', $visit->record_id));
        $new = $repo->insert($this->row($patient->patient_id, 'imaging', '2026-10-05', 'b'));
        $photo = $repo->insert($this->row($patient->patient_id, 'photo', null, 'c'));

        $rows = $repo->forPatient($patient->patient_id);
        $this->assertSame([$new, $old], array_map(fn ($r) => (int) $r->id, $rows));
        $this->assertSame('2026-10-01', $rows[1]->visit_date);
        $this->assertSame([$old], array_map(fn ($r) => (int) $r->id, $repo->forPatient($patient->patient_id, $visit->record_id)));
        $this->assertSame($photo, (int) $repo->photo($patient->patient_id)->id);
        $this->assertSame([$patient->patient_id], $repo->withPhoto([$patient->patient_id, 'P999']));
        $this->assertFalse(property_exists($repo->findPublic($new), 'path'));
        $this->assertTrue($repo->visitBelongsTo($visit->record_id, $patient->patient_id));
        $this->assertFalse($repo->visitBelongsTo($visit->record_id, 'P999'));
        $this->assertSame(1, $repo->delete($new));
        $this->assertNull($repo->find($new));
    }

    public function test_patients_with_their_breed_in_english_and_whether_they_have_a_photo(): void
    {
        $this->seedClinic();
        $luna = $this->makePatient(['breed_id' => $this->breedId('Dog', 'Labrador')]);
        $tom = $this->create('patients', ['owner_id' => $luna->owner_id, 'name' => 'Tom', 'species_id' => $this->speciesId('Cat')]);
        (new AttachmentRepository)->insert($this->row($tom->patient_id, 'photo', null, 'p'));

        $rows = array_map(fn ($r) => [$r->patient_id, $r->species, $r->breed, (int) $r->has_photo], (new AttachmentRepository)->patientsWithBreed());
        $this->assertSame([[$luna->patient_id, 'Dog', 'Labrador', 0], [$tom->patient_id, 'Cat', null, 1]], $rows);
    }
}
