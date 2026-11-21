<?php

namespace Tests\Feature\Repositories;

use App\Repositories\RecordRepository;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

class RecordRepositoryTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private RecordRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedClinic();
        $this->repo = new RecordRepository;
    }

    /**
     * Every owner row the app is handed says whether the address in it is the
     * one the owner confirmed — worked out once, where that rule lives, so a
     * list, a card and the decision to send can't disagree. The hash of the
     * pending link is not in it: the app has no use for it, and it is the one
     * secret among those columns.
     */
    public function test_an_owner_row_says_whether_its_address_is_confirmed(): void
    {
        $id = $this->repo->insertWithNewId('owners', ['name' => 'Μαρία', 'email' => 'maria@example.com']);
        Tenant::table('owners')->where('owner_id', $id)->update(['email_token' => 'secret-hash', 'email_token_for' => 'maria@example.com']);

        $row = $this->repo->find('owners', $id);
        $this->assertFalse($row['email_confirmed']);
        $this->assertArrayNotHasKey('email_token', $row);
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertSame('maria@example.com', $row['email_token_for']); // the clinic may see which address it went to

        // Confirmed, and the lists say the same as the card.
        Tenant::table('owners')->where('owner_id', $id)->update(['email_confirmed_as' => 'maria@example.com']);
        $this->assertTrue($this->repo->find('owners', $id)['email_confirmed']);
        $this->assertTrue($this->repo->paginate('owners', [], null, ['column' => 'owner_id', 'dir' => 'asc'], 0, 10)['rows'][0]['email_confirmed']);

        // Changed since: unconfirmed again, with nothing to clear.
        Tenant::table('owners')->where('owner_id', $id)->update(['email' => 'maria@work.example.com']);
        $this->assertFalse($this->repo->find('owners', $id)['email_confirmed']);

        // A table with no address to confirm has no such answer to give.
        $patient = $this->makePatient();
        $this->assertArrayNotHasKey('email_confirmed', (array) $this->repo->find('patients', $patient->patient_id));
    }

    public function test_ids_are_sequential_per_prefix_and_ignore_foreign_ones(): void
    {
        $this->assertSame('O001', $this->repo->insertWithNewId('owners', ['name' => 'A']));
        $this->assertSame('O002', $this->repo->insertWithNewId('owners', ['name' => 'B']));
        DB::table('owners')->insert(['user_id' => $this->user->id, 'owner_id' => 'X999', 'name' => 'Imported with another ID']);
        DB::table('owners')->insert(['user_id' => $this->user->id, 'owner_id' => 'O010', 'name' => 'Imported']);
        $this->assertSame('O011', $this->repo->nextId('owners'));

        // Another user's codes don't count: each clinic numbers from O001.
        $other = $this->otherClinic()->id;
        $this->assertSame('O001', Tenant::act($other, fn () => $this->repo->insertWithNewId('owners', ['name' => 'Theirs'])));
        $this->assertSame('O011', $this->repo->nextId('owners'));
    }

    public function test_insert_with_new_id_rethrows_other_unique_violations(): void
    {
        $this->makePatient(['microchip' => 'GR1']);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->makePatient(['microchip' => 'GR1']);
    }

    public function test_paginate_filters_searches_sorts_and_pages(): void
    {
        $patient = $this->makePatient();
        foreach (['Γάτα', 'Άλφα', 'Βήτα'] as $name) {
            $this->create('patients', ['owner_id' => $patient->owner_id, 'name' => $name, 'species_id' => $this->speciesId('Cat')]);
        }
        $page = $this->repo->paginate('patients', ['owner_id' => $patient->owner_id], null, ['column' => 'name', 'dir' => 'asc'], 1, 2);
        $this->assertSame(4, $page['total']);
        $this->assertSame(['Βήτα', 'Γάτα'], array_column($page['rows'], 'name'));

        $search = ['pattern' => '%λφ%', 'like' => ['name'], 'in' => [], 'linked' => []];
        $this->assertSame(['Άλφα'], array_column($this->repo->paginate('patients', [], $search, ['column' => 'name', 'dir' => 'asc'], 0, 10)['rows'], 'name'));
    }

    public function test_update_delete_upsert_and_insert_if_missing(): void
    {
        $id = $this->repo->insertWithNewId('owners', ['name' => 'A']);
        $this->assertSame(1, $this->repo->update('owners', $id, ['name' => 'B']));
        $this->assertSame(0, $this->repo->update('owners', $id, ['name' => 'B'])); // nothing changed
        $this->assertSame('B', $this->repo->value('owners', $id, 'name'));

        $this->assertSame('unchanged', $this->repo->upsert('owners', ['owner_id' => $id, 'name' => 'B']));
        $this->assertSame('updated', $this->repo->upsert('owners', ['owner_id' => $id, 'name' => 'C']));
        $this->assertSame('inserted', $this->repo->upsert('owners', ['owner_id' => 'O050', 'name' => 'D']));

        $this->assertTrue($this->repo->insertIfMissing('owners', ['owner_id' => 'O060', 'name' => 'E']));
        $this->assertFalse($this->repo->insertIfMissing('owners', ['owner_id' => 'O060', 'name' => 'other']));
        $this->assertSame('E', $this->repo->value('owners', 'O060', 'name'));

        $this->assertSame(1, $this->repo->delete('owners', 'O060'));
        $this->assertSame(0, $this->repo->delete('owners', 'O060'));
        $this->assertNull($this->repo->find('owners', 'O060'));
    }

    public function test_upsert_many_and_transaction(): void
    {
        $this->repo->upsertMany('owners', [['owner_id' => 'O001', 'name' => 'A'], ['owner_id' => 'O002', 'name' => 'B']]);
        $this->repo->upsertMany('owners', [['owner_id' => 'O001', 'name' => 'A2']]);
        $this->assertSame(['A2', 'B'], DB::table('owners')->orderBy('owner_id')->pluck('name')->all());

        try {
            $this->repo->transaction(function () {
                $this->repo->insertWithNewId('owners', ['name' => 'rolled back']);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(2, $this->repo->count('owners'));
    }

    public function test_labels_columns_counts_and_parents(): void
    {
        $patient = $this->makePatient();
        $this->create('appointments', ['patient_id' => $patient->patient_id, 'start_time' => '2026-10-20 09:00:00', 'status' => 'scheduled']);

        $rows = $this->repo->labelRows('patients');
        $this->assertSame($patient->patient_id, $rows[0]->id);
        $this->assertSame('Λούνα', $rows[0]->label);

        $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000002']); // a namesake, not asked for
        $some = $this->repo->labelRowsFor('owners', [$patient->owner_id]);
        $this->assertSame([[$patient->owner_id, 'Μαρία Παπαδοπούλου', '306900000001', 2]],
            array_map(fn ($r) => [$r->id, $r->label, $r->detail, (int) $r->namesakes], $some));

        $this->assertSame($patient->owner_id, $this->repo->columnsById('patients', ['owner_id'])[$patient->patient_id]['owner_id']);
        $this->assertSame([$patient->patient_id => 1], $this->repo->countsBy('appointments', 'patient_id', [$patient->patient_id, 'P999']));

        $parent = $this->repo->withParent('patients', 'owner_id', ['phone'])[0];
        $this->assertSame([$patient->patient_id, $patient->owner_id, 'Μαρία Παπαδοπούλου', '306900000001'],
            [$parent->row_id, $parent->parent_id, $parent->parent_label, $parent->phone]);
    }

    public function test_find_id_by_name_matches_greek_or_english_ignoring_case_and_accents(): void
    {
        $dog = $this->speciesId('Dog');
        $this->assertSame($dog, $this->repo->findIdByName('species', 'Dog'));
        $this->assertSame($dog, $this->repo->findIdByName('species', 'σκυλος'));
        $this->assertSame($this->breedId('Dog', 'Mixed'), $this->repo->findIdByName('breeds', 'Mixed', ['species_id' => $dog]));
        $this->assertSame($this->breedId('Cat', 'Mixed'), $this->repo->findIdByName('breeds', 'Mixed', ['species_id' => $this->speciesId('Cat')]));
        $this->assertNull($this->repo->findIdByName('species', 'Unicorn'));
    }

    public function test_first_id_can_prefer_active_records(): void
    {
        $this->assertNull($this->repo->firstId('veterinarians', true));
        $this->create('veterinarians', ['name' => 'Inactive', 'status' => 'inactive']);
        $active = $this->create('veterinarians', ['name' => 'Active', 'status' => 'active']);
        $this->assertSame($active->veterinarian_id, $this->repo->firstId('veterinarians', true));
        $this->assertSame('V001', $this->repo->firstId('veterinarians', false));
    }

    /**
     * **«Από … έως …» on a ward asks the whole stay** [284], not the day it
     * began: the four rows below are the four a reader means by «November» —
     * one that began in it, one that ended in it, one that covered the whole of
     * it without beginning or ending in it (which narrowing by `admitted_at`
     * lost, and which is the animal that has been in longest), and one still in
     * the ward from before it. What is left out is what has nothing to do with
     * the month: a stay that ended before it began, and one admitted after it.
     */
    public function test_a_ward_narrowed_to_a_month_holds_every_stay_that_was_in_it(): void
    {
        $patient = $this->makePatient();
        $stay = function (string $name, string $in, ?string $out) use ($patient) {
            $this->create('hospitalizations', ['patient_id' => $patient->patient_id, 'reason' => $name,
                'admitted_at' => $in, 'discharged_at' => $out, 'status' => $out === null ? 'in' : 'discharged']);
        };
        $stay('began in it', '2026-11-20 09:00:00', '2026-12-02 10:00:00');
        $stay('ended in it', '2026-10-25 09:00:00', '2026-11-03 10:00:00');
        $stay('over all of it', '2026-10-01 09:00:00', '2026-12-20 10:00:00');
        $stay('still in', '2026-09-15 09:00:00', null);
        $stay('before it', '2026-10-01 09:00:00', '2026-10-31 23:00:00');
        $stay('after it', '2026-12-01 09:00:00', null);

        $period = ['column' => 'admitted_at', 'from' => '2026-11-01', 'to' => '2026-11-30', 'until' => 'discharged_at'];
        $page = $this->repo->paginate('hospitalizations', [], null, ['column' => 'admitted_at', 'dir' => 'asc'], 0, 25, $period);

        $this->assertSame(['still in', 'over all of it', 'ended in it', 'began in it'], array_column($page['rows'], 'reason'));
        $this->assertSame(4, $page['total']);

        // The day it was discharged is a day it was in: a stay that ended on the
        // first of the month is in that month, hour and all.
        $edge = $this->repo->paginate('hospitalizations', [], null, ['column' => 'admitted_at', 'dir' => 'asc'], 0, 25,
            ['column' => 'admitted_at', 'from' => '2026-11-03', 'to' => '2026-11-03', 'until' => 'discharged_at']);
        $this->assertContains('ended in it', array_column($edge['rows'], 'reason'));
    }

    /**
     * The ward's animals still in are in two: those whose «Expected out» day
     * has gone by, and the rest — an animal due out today, and one with no day
     * at all, being in the rest.
     */
    public function test_a_ward_is_split_by_its_expected_discharge(): void
    {
        $patient = $this->makePatient();
        foreach (['late' => '2026-11-19', 'today' => '2026-11-21', 'later' => '2026-11-25', 'unsaid' => null] as $name => $due) {
            $this->create('hospitalizations', ['patient_id' => $patient->patient_id, 'reason' => $name,
                'admitted_at' => '2026-11-10 09:00:00', 'expected_discharge' => $due, 'status' => 'in']);
        }
        $order = ['column' => 'reason', 'dir' => 'asc'];
        $read = fn (bool $past) => array_column($this->repo->paginate('hospitalizations', [], null, $order, 0, 25, null,
            ['column' => 'expected_discharge', 'before' => '2026-11-21', 'past' => $past])['rows'], 'reason');

        $this->assertSame(['late'], $read(true));
        $this->assertSame(['later', 'today', 'unsaid'], $read(false));
    }
}
