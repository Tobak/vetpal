<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/** RecordService against the real database. */
class RecordServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        app()->setLocale('en');
        $this->service = app(RecordService::class);
    }

    public function test_registry_details_a_sterilization_date_only_while_sterilized(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία'])['id'];
        $base = ['owner_id' => $owner, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'), 'date_of_birth' => '2021-04-12'];
        $refused = function (array $data, string $message) use ($base) {
            try {
                $this->service->create('patients', $data + $base);
                $this->fail($message);
            } catch (RecordException $e) {
                $this->assertSame([$message], $e->errors);
            }
        };

        $p = $this->service->create('patients', $base + ['sterilized' => 'yes', 'sterilized_on' => '2022-03-15', 'color' => 'Λευκό', 'passport_number' => 'GR01-1']);
        $this->assertSame(['2022-03-15', 'Λευκό', 'GR01-1'], [$p['data']['sterilized_on'], $p['data']['color'], $p['data']['passport_number']]);

        // Not sterilized any more (or never): the date goes, whatever was sent.
        $this->assertNull($this->service->update('patients', $p['id'], $base + ['sterilized' => 'no'])['sterilized_on']);
        $this->assertNull($this->service->create('patients', $base + ['sterilized_on' => '2022-03-15'])['data']['sterilized_on']);

        $refused(['sterilized' => 'yes', 'sterilized_on' => now()->addDay()->format('Y-m-d')], '«Sterilization date» can\'t be in the future');
        $refused(['sterilized' => 'yes', 'sterilized_on' => '2020-01-01'], '«Sterilization date» can\'t be before «date of birth»');

        // The other way round: a date of birth moved after the sterilization date names the date of birth.
        $s = $this->service->create('patients', $base + ['sterilized' => 'yes', 'sterilized_on' => '2022-03-15']);
        try {
            $this->service->update('patients', $s['id'], ['date_of_birth' => '2023-01-01'] + $s['data']);
            $this->fail('expected the date of birth to be refused');
        } catch (RecordException $e) {
            $this->assertSame(['«Date Of Birth» can\'t be after «sterilization date»'], $e->errors); // (the column's label)
        }
        // Born the same day it was sterilized is allowed; unchanged dates stay valid.
        $this->assertSame('2022-03-15', $this->service->update('patients', $s['id'], ['date_of_birth' => '2022-03-15'] + $s['data'])['date_of_birth']);
        // A pet passport number belongs to one animal (of this clinic).
        $refused(['passport_number' => 'GR01-1'], 'Duplicate value: Passport number must be unique.');
    }

    public function test_pet_gov_details_are_kept_only_where_they_apply(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία', 'landline' => '2310 222-333', 'municipality' => 'Θεσσαλονίκης', 'postal_code' => '54622'])['data'];
        $this->assertSame(['2310222333', 'Θεσσαλονίκης', '54622'], [$owner['landline'], $owner['municipality'], $owner['postal_code']]);
        $base = ['owner_id' => $owner['owner_id'], 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'), 'date_of_birth' => '2021-04-12'];

        // Not sterilized: the ΕΦΑΓΥΖΣ sample; a disease: its last test (any disease), the titre (leishmaniasis only).
        $p = $this->service->create('patients', $base + ['sterilized' => 'no', 'sample_sent_on' => '2022-01-10', 'sample_code' => 'EF-1',
            'serious_disease' => 'leishmaniasis', 'disease_tested_on' => '2026-09-01', 'antibody_titer' => '1:160',
            'special_role' => 'breeding', 'breeding_approval' => 'ΕΚ-77', 'mutilated' => 'no', 'rabies_vaccinated_on' => '2026-03-02'])['data'];
        $this->assertSame(['2022-01-10', 'EF-1', '2026-09-01', '1:160', 'ΕΚ-77'],
            [$p['sample_sent_on'], $p['sample_code'], $p['disease_tested_on'], $p['antibody_titer'], $p['breeding_approval']]);

        // Rabies instead: the test date stays (only_if with several values), the titre goes; sterilized: the sample goes.
        $u = $this->service->update('patients', $p['patient_id'], ['serious_disease' => 'rabies', 'sterilized' => 'yes', 'sterilized_on' => '2022-05-01',
            'special_role' => 'therapy'] + $p);
        $this->assertSame(['2026-09-01', null, null, null, null], [$u['disease_tested_on'], $u['antibody_titer'], $u['sample_sent_on'], $u['sample_code'], $u['breeding_approval']]);
        // No disease: its test date goes too.
        $this->assertNull($this->service->update('patients', $p['patient_id'], ['serious_disease' => null] + $u)['disease_tested_on']);

        foreach ([
            [['died_on' => now()->addDay()->format('Y-m-d')], '«Date of death» can\'t be in the future'],
            [['died_on' => '2020-01-01'], '«Date of death» can\'t be before «date of birth»'],
            [['rabies_vaccinated_on' => '2019-05-05'], '«Last rabies vaccination» can\'t be before «date of birth»'],
            [['date_of_birth' => now()->addYear()->format('Y-m-d')], '«Date Of Birth» can\'t be in the future'],
        ] as [$data, $message]) {
            try {
                $this->service->create('patients', $data + $base);
                $this->fail($message);
            } catch (RecordException $e) {
                $this->assertSame([$message], $e->errors);
            }
        }
    }

    public function test_create_update_show_delete_round_trip(): void
    {
        $owner = $this->service->create('owners', ['name' => 'Μαρία', 'email' => 'm@example.com']);
        $this->assertSame('O001', $owner['id']);

        // CSV-only name aliases ('species' => 'Dog') are not accepted through the API: IDs are required.
        try {
            $this->service->create('patients', ['owner_id' => 'O001', 'name' => 'Λούνα', 'species' => 'Dog']);
            $this->fail('expected 422');
        } catch (RecordException $e) {
            $this->assertSame(['The field «Species» is required'], $e->errors);
        }

        $patient = $this->service->create('patients', ['owner_id' => 'O001', 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog'),
            'breed_id' => $this->breedId('Dog', 'Mixed'), 'sex' => 'Θηλυκό']);
        $this->assertSame(['P001', $this->breedId('Dog', 'Mixed'), 'Female'], [$patient['id'], $patient['data']['breed_id'], $patient['data']['sex']]);

        $updated = $this->service->update('patients', 'P001', ['owner_id' => 'O001', 'name' => 'Λούνα Β', 'species_id' => $this->speciesId('Dog')]);
        $this->assertSame('Λούνα Β', $updated['name']);
        $this->assertSame('Μαρία', $this->service->show('patients', 'P001')['labels']['owner_id']['O001']);

        // Deleting the owner deletes their pet too (ON DELETE CASCADE).
        $this->service->delete('owners', 'O001');
        $this->assertDatabaseCount('owners', 0);
        $this->assertDatabaseCount('patients', 0);
    }

    public function test_list_with_search_sort_labels_and_counts(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'completed']);

        $opt = $this->service->listOptions('patients', ['q' => 'μαρια', 'sort' => 'owner_id', 'dir' => 'desc']);
        $page = $this->service->list('patients', $opt, 0, 25);
        $this->assertSame(1, $page['total']);
        $this->assertSame('Μαρία Παπαδοπούλου', $page['labels']['owner_id'][$patient->owner_id]);
        $this->assertSame(1, $page['counts']['appointments'][$patient->patient_id]);
    }

    public function test_options_and_next_id(): void
    {
        $patient = $this->makePatient();
        $this->assertSame('Λούνα — Μαρία Παπαδοπούλου', $this->service->options('patients')[0]['label']);
        $this->assertSame('P002', $this->service->nextId('patients'));
        $this->assertSame($this->speciesId('Dog'), collect($this->service->options('breeds'))->firstWhere('id', $this->breedId('Dog', 'Mixed'))['parent']);
        $this->assertSame([$patient->owner_id => 'Μαρία Παπαδοπούλου'], $this->service->optionLabels('owners'));

        // The owner shown under a patient's own owner field: itself, with the
        // contact details, for a link beside the dropdown ('show_contact').
        $this->assertSame(['id' => $patient->owner_id, 'table' => 'owners', 'label' => 'Μαρία Παπαδοπούλου',
            'contact' => ['306900000001', 'maria@example.com']], $this->service->options('owners')[0]['info']);
    }

    public function test_dropdown_labels_are_cached_only_for_one_request(): void
    {
        $this->makePatient();
        $this->assertCount(1, app(RecordService::class)->optionLabels('owners'));
        $this->create('owners', ['name' => 'Νέος']);
        $this->assertCount(1, app(RecordService::class)->optionLabels('owners'), 'same request: cached');

        $this->app->forgetScopedInstances(); // what happens between requests
        Tenant::set($this->user->id); // (the next request's user)
        $this->assertCount(2, app(RecordService::class)->optionLabels('owners'));
    }
}
