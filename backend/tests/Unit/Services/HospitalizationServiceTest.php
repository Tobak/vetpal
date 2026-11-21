<?php

namespace Tests\Unit\Services;

use App\Repositories\HospitalizationRepository;
use App\Repositories\RecordRepository;
use App\Services\HospitalizationService;
use Carbon\CarbonImmutable;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The rules of a stay and the ward it draws, with mocked repositories: no
 * database. What is refused, what is only said, and what is asked of neither.
 */
class HospitalizationServiceTest extends TestCase
{
    private MockInterface&HospitalizationRepository $stays;

    private MockInterface&RecordRepository $records;

    private HospitalizationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->stays = Mockery::mock(HospitalizationRepository::class);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->records->shouldReceive('value')->with('patients', 'P001', 'name')->andReturn('Λούνα')->byDefault();
        $this->records->shouldReceive('value')->with('cages', 'D001', 'name')->andReturn('Κλουβί 1')->byDefault();
        $this->service = new HospitalizationService($this->stays, $this->records);
    }

    private function row(array $over = []): array
    {
        return $over + ['stay_id' => 'Y001', 'patient_id' => 'P001', 'cage_id' => 'D001', 'status' => 'in',
            'admitted_at' => '2026-11-16 10:00:00', 'discharged_at' => null, 'expected_discharge' => null];
    }

    /* ------------------------------------------------------- what is refused */

    public function test_an_animal_already_in_hospital_is_not_admitted_twice(): void
    {
        $this->stays->shouldReceive('openFor')->once()->with('P001', 'Y001')
            ->andReturn((object) ['stay_id' => 'Y000', 'admitted_at' => '2026-11-15 18:30:00']);

        // Named by the animal and the hour, never by the code of the other stay.
        $this->assertSame(['Λούνα is already in hospital, since 2026-11-15 18:30.'],
            $this->service->rowErrors($this->row()));
    }

    /**
     * A create has no code yet — the id is generated after the row is validated
     * — so the query is told to leave nothing out.
     */
    public function test_a_new_stay_is_checked_without_a_code_of_its_own(): void
    {
        $this->stays->shouldReceive('openFor')->once()->with('P001', '')->andReturn(null);

        $row = $this->row();
        unset($row['stay_id']);
        $this->assertSame([], $this->service->rowErrors($row));
    }

    /** The pet deleted between the two: the refusal stands, without a name. */
    public function test_an_animal_with_no_name_left_is_still_refused(): void
    {
        $this->records->shouldReceive('value')->with('patients', 'P009', 'name')->andReturn(null);
        $this->stays->shouldReceive('openFor')->once()
            ->andReturn((object) ['stay_id' => 'Y000', 'admitted_at' => '2026-11-15 18:30:00']);

        $this->assertSame(['This animal is already in hospital, since 2026-11-15 18:30.'],
            $this->service->rowErrors($this->row(['patient_id' => 'P009'])));
    }

    public function test_a_stay_that_has_ended_needs_the_hour_it_ended(): void
    {
        $this->stays->shouldNotReceive('openFor'); // it is not open: nothing to clash with

        foreach (['discharged', 'died', 'referred'] as $status) {
            $this->assertSame(['«Discharged» is needed once the animal has left.'],
                $this->service->rowErrors($this->row(['status' => $status])), $status);
        }
    }

    public function test_a_stay_that_has_ended_and_says_when_is_fine(): void
    {
        $this->assertSame([], $this->service->rowErrors($this->row([
            'status' => 'discharged', 'discharged_at' => '2026-11-18 09:00:00',
        ])));
    }

    public function test_the_day_it_is_expected_out_cannot_be_before_the_day_it_came_in(): void
    {
        $this->stays->shouldReceive('openFor')->andReturn(null);

        $this->assertSame(['«Expected out» can\'t be before «admitted»'],
            $this->service->rowErrors($this->row(['expected_discharge' => '2026-11-15'])));
        // The day it came in is itself allowed: in this morning, out tonight.
        $this->assertSame([], $this->service->rowErrors($this->row(['expected_discharge' => '2026-11-16'])));
    }

    /* ---------------------------------------------------- what is only said */

    public function test_a_cage_that_already_holds_an_animal_is_worth_a_word(): void
    {
        $this->stays->shouldReceive('openInCage')->once()->with('D001', 'Y001')->andReturn([
            (object) ['stay_id' => 'Y002', 'admitted_at' => '2026-11-15 18:30:00', 'patient' => 'Μίλο'],
            (object) ['stay_id' => 'Y003', 'admitted_at' => '2026-11-16 08:00:00', 'patient' => null],
        ]);

        $this->assertSame([
            'Cage «Κλουβί 1» already has Μίλο in it, in since 2026-11-15 18:30.',
            'Cage «Κλουβί 1» already has an animal in it, in since 2026-11-16 08:00.',
        ], $this->service->rowWarnings($this->row()));
    }

    public function test_an_empty_cage_is_worth_no_word(): void
    {
        $this->stays->shouldReceive('openInCage')->once()->andReturn([]);

        $this->assertSame([], $this->service->rowWarnings($this->row()));
    }

    /**
     * A discharged animal holds no cage, and a stay whose cage was deleted is
     * in none to share: neither asks the database anything.
     */
    public function test_nothing_is_asked_about_a_row_that_holds_no_cage(): void
    {
        $this->stays->shouldNotReceive('openInCage');

        $this->assertSame([], $this->service->rowWarnings($this->row(['status' => 'discharged'])));
        $this->assertSame([], $this->service->rowWarnings($this->row(['cage_id' => null])));
    }

    /** A cage deleted between the save and the word is named by its code, not by nothing. */
    public function test_a_cage_without_a_name_is_named_by_its_code(): void
    {
        $this->records->shouldReceive('value')->with('cages', 'D007', 'name')->andReturn(null);
        $this->stays->shouldReceive('openInCage')->once()->andReturn([
            (object) ['stay_id' => 'Y002', 'admitted_at' => '2026-11-15 18:30:00', 'patient' => 'Μίλο'],
        ]);

        $this->assertSame(['Cage «D007» already has Μίλο in it, in since 2026-11-15 18:30.'],
            $this->service->rowWarnings($this->row(['cage_id' => 'D007'])));
    }

    public function test_the_word_is_the_clinics_own_language(): void
    {
        app()->setLocale('el');
        $this->stays->shouldReceive('openInCage')->once()->andReturn([
            (object) ['stay_id' => 'Y002', 'admitted_at' => '2026-11-15 18:30:00', 'patient' => 'Μίλο'],
        ]);

        $this->assertSame(['Στο κλουβί «Κλουβί 1» βρίσκεται ήδη ο/η Μίλο, από 2026-11-15 18:30.'],
            $this->service->rowWarnings($this->row()));
    }

    /* ----------------------------------------------------------- the board */

    public function test_a_days_figure_counts_the_open_stays_admitted_by_its_end(): void
    {
        $today = now()->toDateString();
        $this->stays->shouldReceive('countInOn')->once()
            ->with(now()->addDay()->toDateString().' 00:00:00', null)->andReturn(3);

        $this->assertSame(3, $this->service->onDay($today));
    }

    public function test_a_day_still_to_come_counts_the_stays_expected_in_on_it(): void
    {
        $day = now()->addDays(3)->toDateString();
        $this->stays->shouldReceive('countInOn')->once()
            ->with(now()->addDays(4)->toDateString().' 00:00:00', $day)->andReturn(1);

        $this->assertSame(1, $this->service->onDay($day));
    }

    /**
     * The badge's number is the bare count and asks for no rows at all: it is
     * read by every open page on a timer, which board() above is not.
     */
    public function test_the_ward_count_is_the_count_and_no_rows(): void
    {
        $this->stays->shouldReceive('openCount')->once()->andReturn(4);
        $this->stays->shouldNotReceive('current');

        $this->assertSame(4, $this->service->inWard());
    }

    public function test_the_board_names_what_it_draws_and_says_times_to_the_minute(): void
    {
        $this->stays->shouldReceive('openCount')->once()->andReturn(3);
        $this->stays->shouldReceive('overdueCount')->once()->with(CarbonImmutable::now()->toDateString())->andReturn(1);
        $this->stays->shouldReceive('current')->once()->with(HospitalizationService::BOARD)->andReturn([
            (object) ['stay_id' => 'Y001', 'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner' => 'Μαρία',
                'cage_id' => 'D001', 'cage' => 'Κλουβί 1', 'vet' => 'Ελένη', 'reason' => 'Γαστρεντερίτιδα',
                'admitted_at' => '2026-11-15 18:30:00', 'expected_discharge' => '2026-11-18',
                'last_checked_at' => '2026-11-16 08:15:00'],
        ]);

        $board = $this->service->board();

        // The count is the clinic's own and not the page's: the rows are capped.
        $this->assertSame(3, $board['count']);
        $this->assertSame([[
            'id' => 'Y001', 'patient_id' => 'P001', 'patient' => 'Λούνα', 'owner' => 'Μαρία',
            'cage_id' => 'D001', 'cage' => 'Κλουβί 1', 'vet' => 'Ελένη', 'reason' => 'Γαστρεντερίτιδα',
            'admitted_at' => '2026-11-15 18:30', 'expected_discharge' => '2026-11-18',
            'last_checked_at' => '2026-11-16 08:15',
        ]], $board['rows']);
    }

    /* ------------------------------------------------- who is in each cage */

    /**
     * The cages' own column: the animals in each, longest in first, and two
     * where two kittens share one. The cages nobody is in are simply absent —
     * an empty cell is what «free» looks like.
     */
    public function test_what_is_in_each_cage_is_grouped_by_the_cage(): void
    {
        $this->stays->shouldReceive('openInCages')->once()->with(['D001', 'D002', 'D003'])->andReturn([
            (object) ['cage_id' => 'D001', 'stay_id' => 'Y001', 'admitted_at' => '2026-11-15 18:30:00', 'patient' => 'Λούνα'],
            (object) ['cage_id' => 'D003', 'stay_id' => 'Y002', 'admitted_at' => '2026-11-16 09:00:00', 'patient' => 'Μίτση'],
            (object) ['cage_id' => 'D003', 'stay_id' => 'Y003', 'admitted_at' => '2026-11-16 11:00:00', 'patient' => 'Νίκος'],
        ]);

        $this->assertSame(['D001' => ['Λούνα'], 'D003' => ['Μίτση', 'Νίκος']],
            $this->service->occupants(['D001', 'D002', 'D003']));
    }

    /**
     * An animal whose record has gone without leaving even its name is still
     * an animal in a cage: the cage must not read free. The empty name is the
     * browser's to word, nothing here being translated.
     */
    public function test_a_stay_with_no_name_left_still_fills_its_cage(): void
    {
        $this->stays->shouldReceive('openInCages')->once()->andReturn([
            (object) ['cage_id' => 'D001', 'stay_id' => 'Y001', 'admitted_at' => '2026-11-15 18:30:00', 'patient' => null],
        ]);

        $this->assertSame(['D001' => ['']], $this->service->occupants(['D001']));
    }

    /** Nobody has looked at it yet, and its pet has gone: the row still draws. */
    public function test_a_stay_with_nothing_on_its_sheet_and_no_pet_left_still_draws(): void
    {
        $this->stays->shouldReceive('openCount')->once()->andReturn(1);
        $this->stays->shouldReceive('overdueCount')->once()->andReturn(0);
        $this->stays->shouldReceive('current')->once()->andReturn([
            (object) ['stay_id' => 'Y001', 'patient_id' => null, 'patient' => 'Λούνα — Μαρία', 'owner' => null,
                'cage_id' => null, 'cage' => null, 'vet' => null, 'reason' => 'Παρακολούθηση',
                'admitted_at' => '2026-11-15 18:30:00', 'expected_discharge' => null, 'last_checked_at' => null],
        ]);

        $row = $this->service->board()['rows'][0];

        $this->assertNull($row['patient_id']);
        $this->assertSame('Λούνα — Μαρία', $row['patient']); // the name the stay kept
        $this->assertNull($row['last_checked_at']);
        $this->assertNull($row['cage']);
    }
}
