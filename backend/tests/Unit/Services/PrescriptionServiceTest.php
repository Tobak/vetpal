<?php

namespace Tests\Unit\Services;

use App\Exceptions\RecordException;
use App\Repositories\PrescriptionRepository;
use App\Repositories\RecordRepository;
use App\Services\PrescriptionService;
use App\Services\RecordService;
use Closure;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class PrescriptionServiceTest extends TestCase
{
    private MockInterface&RecordService $records;

    private MockInterface&RecordRepository $repo;

    private MockInterface&PrescriptionRepository $prescriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->records = Mockery::mock(RecordService::class);
        $this->repo = Mockery::mock(RecordRepository::class);
        $this->prescriptions = Mockery::mock(PrescriptionRepository::class);
        $this->repo->shouldReceive('transaction')->andReturnUsing(fn (Closure $work) => $work());
    }

    private function service(): PrescriptionService
    {
        return new PrescriptionService($this->records, $this->repo, $this->prescriptions);
    }

    public function test_updates_known_rows_adds_new_ones_and_deletes_the_rest_with_only_the_medicines_fields(): void
    {
        $this->records->shouldReceive('update')->once()->with('prescriptions', 'Q001', ['issued_on' => '2026-11-15']);
        $this->repo->shouldReceive('pluckWhereIn')->with('prescription_items', 'prescription_id', ['Q001'], 'item_id')
            ->andReturn(['N001', 'N002']);
        // The prescription travels with the row and nothing else does: a
        // prescription_id or an item_id sent along cannot move a medicine.
        $this->records->shouldReceive('update')->once()
            ->with('prescription_items', 'N001', ['prescription_id' => 'Q001', 'medicine' => 'Μελοξικάμη', 'dose' => '0,4 ml']);
        $this->records->shouldReceive('create')->once()
            ->with('prescription_items', ['prescription_id' => 'Q001', 'medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes']);
        $this->records->shouldReceive('delete')->once()->with('prescription_items', 'N002');
        $this->prescriptions->shouldReceive('items')->with('Q001')
            ->andReturn([['item_id' => 'N001', 'antimicrobial' => 'no', 'add_to_medications' => 'no']]);
        $this->repo->shouldReceive('find')->with('prescriptions', 'Q001')
            ->andReturn(['prescription_id' => 'Q001', 'patient_id' => null]);

        $saved = $this->service()->save('Q001', ['issued_on' => '2026-11-15'], [
            ['item_id' => 'N001', 'medicine' => 'Μελοξικάμη', 'dose' => '0,4 ml', 'prescription_id' => 'Q999'],
            ['medicine' => 'Αμοξικιλλίνη', 'antimicrobial' => 'yes', 'stock' => '99'],
            'not a row',
        ]);

        $this->assertSame('Q001', $saved['id']);
    }

    public function test_row_errors_are_numbered_and_thrown_together(): void
    {
        $this->records->shouldReceive('create')->with('prescriptions', [])->andReturn(['id' => 'Q002', 'data' => []]);
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([]);
        $this->records->shouldReceive('create')->with('prescription_items', Mockery::any())
            ->andThrowExceptions([new RecordException(['Bad']), new RecordException(['Worse', 'Worst'])]);

        try {
            $this->service()->save(null, [], [['medicine' => ''], ['medicine' => '']]);
            $this->fail('no exception');
        } catch (RecordException $e) {
            $this->assertSame(['Medicine 1: Bad', 'Medicine 2: Worse', 'Medicine 2: Worst'], $e->errors);
        }
    }

    public function test_a_prescription_left_with_no_medicines_is_refused(): void
    {
        $this->records->shouldReceive('create')->with('prescriptions', [])->andReturn(['id' => 'Q003', 'data' => []]);
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([]);
        $this->prescriptions->shouldReceive('items')->with('Q003')->andReturn([]);

        try {
            $this->service()->save(null, [], []);
            $this->fail('no exception');
        } catch (RecordException $e) {
            $this->assertSame(['A prescription needs at least one medicine.'], $e->errors);
            $this->assertSame(422, $e->status);
        }
    }

    /* ----------------------------------------------- how long it is good for */

    public function test_valid_until_is_five_days_for_an_antimicrobial_and_three_weeks_otherwise(): void
    {
        $this->assertSame('2026-11-20', PrescriptionService::validUntil('2026-11-15', true));
        $this->assertSame('2026-12-06', PrescriptionService::validUntil('2026-11-15', false));
        // Across a month's end, and a leap day, both of which Carbon counts for us.
        $this->assertSame('2027-01-02', PrescriptionService::validUntil('2026-12-28', true));
        $this->assertSame('2028-03-01', PrescriptionService::validUntil('2028-02-25', true));
    }

    public function test_restamping_a_prescription_writes_the_date_from_its_own_medicines(): void
    {
        $this->repo->shouldReceive('value')->with('prescriptions', 'Q001', 'issued_on')->andReturn('2026-11-15');
        $this->prescriptions->shouldReceive('items')->with('Q001')->andReturn([['antimicrobial' => 'no'], ['antimicrobial' => 'yes']]);
        $this->repo->shouldReceive('update')->once()->with('prescriptions', 'Q001', ['valid_until' => '2026-11-20']);

        $this->service()->restamp('prescriptions', 'Q001');
    }

    public function test_a_medicine_moved_between_prescriptions_restamps_both(): void
    {
        $this->repo->shouldReceive('value')->with('prescription_items', 'N001', 'prescription_id')->andReturn('Q002');
        foreach (['Q002', 'Q001'] as $id) {
            $this->repo->shouldReceive('value')->with('prescriptions', $id, 'issued_on')->andReturn('2026-11-15');
            $this->prescriptions->shouldReceive('items')->with($id)->andReturn([['antimicrobial' => 'no']]);
            $this->repo->shouldReceive('update')->once()->with('prescriptions', $id, ['valid_until' => '2026-12-06']);
        }

        $this->service()->restamp('prescription_items', 'N001', ['prescription_id' => 'Q001']);
    }

    public function test_a_prescription_with_no_medicines_is_left_saying_nothing(): void
    {
        $this->repo->shouldReceive('value')->with('prescriptions', 'Q001', 'issued_on')->andReturn('2026-11-15');
        $this->prescriptions->shouldReceive('items')->with('Q001')->andReturn([]);
        $this->repo->shouldReceive('update')->once()->with('prescriptions', 'Q001', ['valid_until' => null]);

        $this->service()->restamp('prescriptions', 'Q001');
    }

    public function test_a_prescription_that_is_gone_is_not_written_to(): void
    {
        $this->repo->shouldReceive('value')->with('prescriptions', 'Q001', 'issued_on')->andReturn(null);
        $this->repo->shouldNotReceive('update');

        $this->service()->restamp('prescriptions', 'Q001');
    }

    /* --------------------------------------------------------- the warning */

    public function test_the_warning_reads_the_date_off_the_row_and_asks_why(): void
    {
        $this->prescriptions->shouldReceive('hasAntimicrobial')->with('Q001')->andReturn(true);
        $this->assertSame(['Valid until 2026-11-20 — five days, because it names an antimicrobial.'],
            $this->service()->rowWarnings(['prescription_id' => 'Q001', 'valid_until' => '2026-11-20']));

        $this->prescriptions->shouldReceive('hasAntimicrobial')->with('Q002')->andReturn(false);
        $this->assertSame(['Valid until 2026-12-06 — three weeks.'],
            $this->service()->rowWarnings(['prescription_id' => 'Q002', 'valid_until' => '2026-12-06']));
    }

    public function test_nothing_is_said_about_a_prescription_with_no_validity_yet(): void
    {
        $this->assertSame([], $this->service()->rowWarnings(['prescription_id' => 'Q001', 'valid_until' => null]));
    }

    /* ------------------------------------- what the animal takes at home */

    public function test_only_ticked_medicines_without_one_already_become_medications(): void
    {
        $this->records->shouldReceive('create')->once()->with('prescriptions', [])->andReturn(['id' => 'Q001', 'data' => []]);
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([]);
        $this->prescriptions->shouldReceive('items')->with('Q001')->andReturn([
            ['item_id' => 'N001', 'medicine' => 'Αμοξικιλλίνη', 'strength' => '250 mg', 'dose' => '1 δισκίο',
                'frequency' => 'ανά 12 ώρες', 'route' => 'oral', 'days' => 7, 'warnings' => 'Με τροφή',
                'antimicrobial' => 'yes', 'add_to_medications' => 'yes', 'medication_id' => null],
            // Ticked, but it has already made one: left alone.
            ['item_id' => 'N002', 'medicine' => 'Μελοξικάμη', 'add_to_medications' => 'yes', 'medication_id' => 'T009'],
            // Not ticked at all.
            ['item_id' => 'N003', 'medicine' => 'Ομεπραζόλη', 'add_to_medications' => 'no', 'medication_id' => null],
        ]);
        $this->repo->shouldReceive('find')->with('prescriptions', 'Q001')
            ->andReturn(['prescription_id' => 'Q001', 'patient_id' => 'P001', 'record_id' => 'H001', 'issued_on' => '2026-11-15']);
        $this->records->shouldReceive('create')->once()->with('medications', [
            'patient_id' => 'P001', 'record_id' => 'H001', 'drug' => 'Αμοξικιλλίνη 250 mg', 'dose' => '1 δισκίο',
            'frequency' => 'ανά 12 ώρες', 'route' => 'oral', 'start_date' => '2026-11-15', 'end_date' => '2026-11-21',
            'notes' => 'Με τροφή',
        ])->andReturn(['id' => 'T010', 'data' => []]);
        $this->repo->shouldReceive('update')->once()->with('prescription_items', 'N001', ['medication_id' => 'T010']);

        $this->service()->save(null, [], []);
    }

    public function test_nothing_is_written_home_for_a_prescription_whose_pet_is_gone(): void
    {
        $this->records->shouldReceive('create')->once()->with('prescriptions', [])->andReturn(['id' => 'Q001', 'data' => []]);
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([]);
        $this->prescriptions->shouldReceive('items')->with('Q001')->andReturn([
            ['item_id' => 'N001', 'medicine' => 'Αμοξικιλλίνη', 'add_to_medications' => 'yes', 'medication_id' => null],
        ]);
        $this->repo->shouldReceive('find')->with('prescriptions', 'Q001')
            ->andReturn(['prescription_id' => 'Q001', 'patient_id' => null, 'issued_on' => '2026-11-15']);
        $this->records->shouldNotReceive('create')->with('medications', Mockery::any());

        $this->service()->save(null, [], []);
    }
}
