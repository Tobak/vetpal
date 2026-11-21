<?php

namespace Tests\Unit\Services;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Exceptions\RecordException;
use App\Repositories\RecordRepository;
use App\Services\AppointmentService;
use App\Services\RecordService;
use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use PDOException;
use Tests\TestCase;

/** RecordService logic with a mocked repository: no database. */
class RecordServiceTest extends TestCase
{
    private MockInterface&RecordRepository $repo;

    private RecordService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Tenant::set(1); // labels are cached per user
        $this->repo = Mockery::mock(RecordRepository::class);
        // Defaults for calls a test doesn't care about; tests set their own expectations on top.
        $this->repo->shouldReceive('countsBy')->andReturn([])->byDefault();
        $this->repo->shouldReceive('labelRows')->andReturn([])->byDefault();
        $this->repo->shouldReceive('labelRowsFor')->andReturn([])->byDefault();
        $this->repo->shouldReceive('pluckWhereIn')->andReturn([])->byDefault(); // nothing linked
        $this->repo->shouldReceive('parentLabels')->andReturn([])->byDefault();
        // What a deleted record was called, read for the activity log [342] before it goes.
        $this->repo->shouldReceive('nameOf')->andReturn(null)->byDefault();
        // What a row keeps of a record being deleted ('keeps_name'): asserted where
        // that is the point, ignored everywhere else.
        $this->repo->shouldReceive('keepNames')->andReturn(0)->byDefault();
        // An animal in hospital ('held_by'): none, except where that is the point.
        $this->repo->shouldReceive('linkedIds')->andReturn([])->byDefault();
        // The clinic's first room, which an appointment's empty room box takes ('default_first').
        $this->repo->shouldReceive('firstId')->with('rooms', false)->andReturn('W001')->byDefault();
        $this->service = new RecordService($this->repo);
    }

    private function queryException(int $code): QueryException
    {
        $pdo = new PDOException('db error');
        $pdo->errorInfo = ['HY000', $code, 'db error'];

        return new QueryException('mysql', 'sql', [], $pdo);
    }

    /* ------------------------------------------------------- list options */

    public function test_list_options_accept_only_known_columns_and_strings(): void
    {
        $this->assertSame(['q' => 'λούνα', 'filters' => ['owner_id' => 'O001'], 'period' => null, 'overdue' => null, 'sort' => 'name', 'dir' => 'desc'],
            $this->service->listOptions('patients', ['q' => '  λούνα ', 'owner_id' => 'O001', 'sort' => 'name', 'dir' => 'desc', 'junk' => 'x']));

        // Nothing asked for (or nothing that is a column): the table's own order.
        $this->assertSame(['q' => '', 'filters' => [], 'period' => null, 'overdue' => null, 'sort' => 'name', 'dir' => 'asc'],
            $this->service->listOptions('patients', ['q' => ['x'], 'owner_id' => ['O1'], 'name' => 'Λούνα', 'sort' => 'password', 'dir' => 'DROP']));

        $this->assertSame(100, mb_strlen($this->service->listOptions('owners', ['q' => str_repeat('α', 500)])['q']));
    }

    public function test_overdue_is_asked_only_of_a_ward_and_only_as_0_or_1(): void
    {
        Carbon::setTestNow('2026-11-21 10:00:00');
        $overdue = fn (string $table, array $params) => $this->service->listOptions($table, $params)['overdue'];

        $this->assertSame(['column' => 'expected_discharge', 'before' => '2026-11-21', 'past' => true],
            $overdue('hospitalizations', ['overdue' => '1']));
        $this->assertFalse($overdue('hospitalizations', ['overdue' => '0'])['past'] ?? null);
        $this->assertNull($overdue('hospitalizations', ['overdue' => 'yes']));
        $this->assertNull($overdue('hospitalizations', []));
        $this->assertNull($overdue('appointment_requests', ['overdue' => '1']));
        Carbon::setTestNow();
    }

    /**
     * An enum filter may name **several** of its codes [244], which is what the
     * lower half of a queue is asked for — every status but «pending». One
     * code is still one value and not a list of one, so nothing else about a
     * filter changes; a name that is not one of the field's own codes is no
     * filter at all, among others as on its own, since a widened list is a
     * worse answer than none.
     */
    public function test_an_enum_filter_may_name_several_of_its_codes(): void
    {
        $filters = fn (array $params) => $this->service->listOptions('appointment_requests', $params)['filters'];

        $this->assertSame(['status' => ['booked', 'declined', 'withdrawn']],
            $filters(['status' => 'booked,declined,withdrawn']));
        $this->assertSame(['status' => 'pending'], $filters(['status' => 'pending']));
        $this->assertSame([], $filters(['status' => 'booked,nonsense']));
        $this->assertSame([], $filters(['status' => 'booked,']));
        $this->assertSame([], $filters(['status' => 'nonsense']));
        // A link is one record, as it always was: a comma is no part of an ID.
        $this->assertSame(['patient_id' => 'P001,P002'], $filters(['patient_id' => 'P001,P002']));
    }

    /**
     * «Από … έως …»: a list read by a date can be asked for a period, which is
     * the one question the calendar and the cards cannot answer. Either bound
     * on its own is a half-open period; a list ordered by a **name** has no
     * such column and is asked nothing; and anything that is not a real day is
     * no period rather than an error, as a filter naming no record is.
     */
    public function test_a_list_read_by_a_date_takes_a_period(): void
    {
        $period = fn (string $table, array $params) => $this->service->listOptions($table, $params)['period'];

        $this->assertSame(['column' => 'start_time', 'from' => '2026-11-01', 'to' => '2026-11-30', 'until' => null],
            $period('appointments', ['from' => '2026-11-01', 'to' => '2026-11-30']));
        $this->assertSame(['column' => 'visit_date', 'from' => '2026-11-01', 'to' => null, 'until' => null],
            $period('clinical_history', ['from' => '2026-11-01']));
        $this->assertSame(['column' => 'issued_on', 'from' => null, 'to' => '2026-11-30', 'until' => null],
            $period('prescriptions', ['to' => '2026-11-30']));
        // A table whose rows **last** hands its far end over too (the Registry's
        // 'period_end'), which is what makes the period an overlap [284]: a stay
        // is in last week if it was in the ward at any point of it.
        $this->assertSame(['column' => 'admitted_at', 'from' => '2026-11-01', 'to' => '2026-11-30', 'until' => 'discharged_at'],
            $period('hospitalizations', ['from' => '2026-11-01', 'to' => '2026-11-30']));

        $this->assertNull($period('appointments', []));
        $this->assertNull($period('appointments', ['from' => '', 'to' => null]));
        // Not a day: 31 November, a time, an array, something else entirely.
        $this->assertNull($period('appointments', ['from' => '2026-11-31']));
        $this->assertNull($period('appointments', ['from' => '2026-11-01 10:00']));
        $this->assertNull($period('appointments', ['from' => ['2026-11-01']]));
        $this->assertNull($period('appointments', ['from' => 'χθες']));
        // A list ordered by a name has no period at all.
        $this->assertNull($period('patients', ['from' => '2026-11-01', 'to' => '2026-11-30']));
        $this->assertNull($period('owners', ['from' => '2026-11-01']));
    }

    /**
     * A list draws no code column any more, so what it is sorted by has to be
     * something the reader can see: a table says so itself (Registry 'order'),
     * and only where the request asks for nothing.
     */
    public function test_a_list_asked_for_no_order_takes_the_tables_own(): void
    {
        foreach ([['patients', 'name', 'asc'], ['clinical_history', 'visit_date', 'desc'],
            ['ledger_entries', 'entry_date', 'desc'], ['stock_batches', 'expiry_date', 'asc']] as [$table, $column, $dir]) {
            $opt = $this->service->listOptions($table, []);
            $this->assertSame([$column, $dir], [$opt['sort'], $opt['dir']], $table);
        }

        // A table with no order of its own goes on sorting by its code, as every list used to.
        $usage = $this->service->listOptions('stock_usage', []);
        $this->assertSame(['usage_id', 'asc'], [$usage['sort'], $usage['dir']]);

        // What the reader asked for is never overridden — a column clicked reads
        // ascending whatever the table's own direction is.
        $asked = $this->service->listOptions('ledger_entries', ['sort' => 'amount']);
        $this->assertSame(['amount', 'asc'], [$asked['sort'], $asked['dir']]);
        $this->assertSame('desc', $this->service->listOptions('patients', ['sort' => 'name', 'dir' => 'desc'])['dir']);
    }

    public function test_list_builds_search_and_sort_criteria_for_the_repository(): void
    {
        $this->repo->shouldReceive('paginate')->once()->withArgs(function ($table, $filters, $search, $order, $offset, $limit) {
            return $table === 'appointments' && $filters === ['patient_id' => 'P001']
                && $search['pattern'] === '%50\%\_ολοκλ%'                       // % and _ escaped
                && in_array('reason', $search['like'], true) && ! in_array('status', $search['like'], true)
                && $search['linked'] === ['patient_id' => 'patients', 'veterinarian_id' => 'veterinarians', 'room_id' => 'rooms']
                && $order === ['column' => 'patient_id', 'dir' => 'asc', 'linked' => 'patients']
                && $offset === 0 && $limit === 100;                                   // capped
        })->andReturn(['rows' => [], 'total' => 0]);
        $this->repo->shouldReceive('labelRows')->andReturn([]);

        $this->service->list('appointments', ['q' => '50%_ολοκλ', 'filters' => ['patient_id' => 'P001'], 'sort' => 'patient_id', 'dir' => 'asc'], 0, 1000);
    }

    public function test_numbers_typed_with_spaces_or_prefixes_search_phone_and_vat_by_digits(): void
    {
        $searches = [];
        $this->repo->shouldReceive('paginate')->andReturnUsing(function ($t, $f, $search) use (&$searches) {
            $searches[] = $search;

            return ['rows' => [], 'total' => 0];
        });
        foreach (['+30 690-000 (0001)', 'EL 105.599.184', 'Μαρία 2'] as $q) {
            $this->service->list('owners', ['q' => $q, 'filters' => [], 'sort' => 'owner_id', 'dir' => 'asc'], 0, 25);
        }
        // The phone alone: a list searches the columns it draws, and the landline and
        // the ΑΦΜ are read on the owner's card. A row answering a search with nothing
        // in it matching what was typed cannot be told from a wrong answer.
        $this->assertSame(['phone' => '%306900000001%'], $searches[0]['digits']);
        $this->assertSame(['phone' => '%105599184%'], $searches[1]['digits']);
        $this->assertArrayNotHasKey('digits', $searches[2]); // words with a number aren't a phone search
    }

    public function test_search_matches_option_labels_in_both_languages(): void
    {
        foreach (['ΟΛΟΚΛΗΡΩΘΗΚΕ', 'complet', 'no_sh'] as $q) {
            $this->repo->shouldReceive('paginate')->once()->withArgs(fn ($t, $f, $search) => ($search['in']['status'] ?? null) === [$q === 'no_sh' ? 'no_show' : 'completed'])
                ->andReturn(['rows' => [], 'total' => 0]);
            $this->repo->shouldReceive('labelRows')->andReturn([]);
            $this->service->list('appointments', ['q' => $q, 'filters' => [], 'sort' => 'appointment_id', 'dir' => 'asc'], 0, 25);
        }
    }

    public function test_option_columns_sort_by_their_label_in_the_ui_language(): void
    {
        foreach (['el' => ['cancelled', 'no_show', 'completed', 'scheduled'], 'en' => ['cancelled', 'completed', 'no_show', 'scheduled']] as $locale => $codes) {
            app()->setLocale($locale);
            $this->repo->shouldReceive('paginate')->once()->withArgs(fn ($t, $f, $s, $order) => $order['codes'] === $codes)->andReturn(['rows' => [], 'total' => 0]);
            $this->repo->shouldReceive('labelRows')->andReturn([]);
            $this->service->list('appointments', ['q' => '', 'filters' => [], 'sort' => 'status', 'dir' => 'asc'], 0, 25);
        }
    }

    public function test_clinical_history_shows_and_searches_the_patients_owner(): void
    {
        $this->repo->shouldReceive('paginate')->once()
            ->withArgs(fn ($t, $f, $search) => $search['linked_parent'] === ['patient_id' => ['patients', 'owner_id']])
            ->andReturn(['rows' => [['record_id' => 'H001', 'patient_id' => 'P001', 'appointment_id' => null]], 'total' => 1]);
        $this->repo->shouldReceive('labelRowsFor')->with('patients', ['P001'])->andReturn([(object) ['id' => 'P001', 'label' => 'Λούνα', 'namesakes' => 1]]);
        $this->repo->shouldReceive('parentLabels')->once()->with('patients', 'owner_id', ['P001'])->andReturn(['P001' => 'Μαρία Παπαδοπούλου']);

        $page = $this->service->list('clinical_history', ['q' => 'Μαρία', 'filters' => [], 'sort' => 'record_id', 'dir' => 'asc'], 0, 25);
        $this->assertSame(['P001' => 'Λούνα — Μαρία Παπαδοπούλου'], $page['labels']['patient_id']);
    }

    public function test_list_returns_rows_with_linked_labels_and_child_counts(): void
    {
        $this->repo->shouldReceive('paginate')->andReturn(['rows' => [['patient_id' => 'P001', 'owner_id' => 'O001', 'species_id' => 'S001', 'breed_id' => null]], 'total' => 1]);
        // Only the linked records on the page are read (no breed: no query for breeds).
        $this->repo->shouldReceive('labelRowsFor')->once()->with('owners', ['O001'])->andReturn([(object) ['id' => 'O001', 'label' => 'Μαρία', 'detail' => null, 'namesakes' => 1]]);
        $this->repo->shouldReceive('labelRowsFor')->once()->with('species', ['S001'])->andReturn([(object) ['id' => 'S001', 'label' => 'Σκύλος', 'namesakes' => 1]]);
        $this->repo->shouldNotReceive('labelRows');
        // An animal's own records are read on its card, so its list links to none
        // of them — and not one COUNT … GROUP BY is run for a column nobody is
        // shown (the Registry's 'related').
        $this->repo->shouldNotReceive('countsBy');

        $page = $this->service->list('patients', ['q' => '', 'filters' => [], 'sort' => 'patient_id', 'dir' => 'asc'], 0, 25);
        $this->assertSame(1, $page['total']);
        $this->assertSame(['owner_id' => ['O001' => 'Μαρία'], 'species_id' => ['S001' => 'Σκύλος']], $page['labels']);
        $this->assertSame([], $page['counts']);
    }

    /**
     * And a list that does link to its children counts those — only those: an
     * owner's animals, never the entries of the books against them.
     */
    public function test_a_list_counts_the_children_it_links_to_and_no_others(): void
    {
        $this->repo->shouldReceive('paginate')->andReturn(['rows' => [['owner_id' => 'O001', 'name' => 'Μαρία']], 'total' => 1]);
        $this->repo->shouldReceive('countsBy')->once()->with('patients', 'owner_id', ['O001'])->andReturn(['O001' => 2]);
        $this->repo->shouldNotReceive('countsBy')->with('ledger_entries', Mockery::any(), Mockery::any());

        $page = $this->service->list('owners', ['q' => '', 'filters' => [], 'sort' => 'owner_id', 'dir' => 'asc'], 0, 25);

        $this->assertSame(['patients' => ['O001' => 2]], $page['counts']);
    }

    /* --------------------------------------------------------- searching */

    public function test_search_names_each_hit_and_asks_for_no_child_counts(): void
    {
        $this->repo->shouldReceive('paginate')->once()
            ->with('patients', [], Mockery::on(fn (array $c) => $c['pattern'] === '%Λού%' && in_array('name', $c['like'], true)),
                ['column' => 'name', 'dir' => 'asc'], 0, 5)
            ->andReturn(['rows' => [['patient_id' => 'P001'], ['patient_id' => 'P002']], 'total' => 2]);
        $this->repo->shouldReceive('labelRowsFor')->with('patients', ['P001', 'P002'])->andReturn([
            (object) ['id' => 'P001', 'label' => 'Λούνα', 'detail' => null, 'namesakes' => 1],
            (object) ['id' => 'P002', 'label' => 'Λουκάνικο', 'detail' => null, 'namesakes' => 1],
        ]);
        // One hop to what the table says names it ('option_with': the owner).
        $this->repo->shouldReceive('parentLabels')->once()->with('patients', 'owner_id', ['P001', 'P002'])
            ->andReturn(['P001' => 'Μαρία Παπαδοπούλου']);
        // The whole point of not going through list(): a box asked letter by
        // letter counts nobody's children.
        $this->repo->shouldNotReceive('countsBy');

        $this->assertSame([
            ['id' => 'P001', 'label' => 'Λούνα — Μαρία Παπαδοπούλου'],
            ['id' => 'P002', 'label' => 'Λουκάνικο'],
        ], $this->service->search('patients', 'Λού', 5));
    }

    public function test_search_for_nothing_asks_the_repository_nothing(): void
    {
        $this->repo->shouldNotReceive('paginate');

        $this->assertSame([], $this->service->search('patients', '', 5));
    }

    /* ------------------------------------------------- dropdown options */

    public function test_option_labels_tell_namesakes_apart_and_are_cached(): void
    {
        // products: a detail (the unit) only where two records share a name —
        // the rule for every table that doesn't ask for 'detail_always'.
        $this->repo->shouldReceive('labelRows')->once()->with('products')->andReturn([
            (object) ['id' => 'M001', 'label' => 'Αμοξικιλλίνη', 'detail' => 'κουτί'],
            (object) ['id' => 'M002', 'label' => 'Αμοξικιλλίνη', 'detail' => 'φιαλίδιο'],
            (object) ['id' => 'M003', 'label' => 'Σύριγγα', 'detail' => 'τεμάχιο'],
        ]);
        $expected = ['M001' => 'Αμοξικιλλίνη (κουτί)', 'M002' => 'Αμοξικιλλίνη (φιαλίδιο)', 'M003' => 'Σύριγγα'];
        $first = $this->service->optionLabels('products');
        $cached = $this->service->optionLabels('products'); // second call: cache, no query (labelRows once)
        $this->assertSame($expected, $first);
        $this->assertSame($expected, $cached);
    }

    public function test_an_owners_option_always_carries_their_phone(): void
    {
        // 'detail_always': an owner is picked by ringing them, so the phone is on
        // every option and not only on a namesake's — showing on some rows and
        // not others reads as missing data. One without a phone is their name.
        $this->repo->shouldReceive('labelRows')->once()->with('owners')->andReturn([
            (object) ['id' => 'O001', 'label' => 'Φωτεινή', 'detail' => '111'],
            (object) ['id' => 'O002', 'label' => 'Φωτεινή', 'detail' => '222'],
            (object) ['id' => 'O003', 'label' => 'Μαρία', 'detail' => '333'],
            (object) ['id' => 'O004', 'label' => 'Νίκος', 'detail' => null],
        ]);

        $this->assertSame(['O001' => 'Φωτεινή (111)', 'O002' => 'Φωτεινή (222)',
            'O003' => 'Μαρία (333)', 'O004' => 'Νίκος'], $this->service->optionLabels('owners'));
    }

    public function test_labels_of_some_records_tell_namesakes_apart_like_the_options(): void
    {
        // A *list's* linked column keeps the plain name, 'detail_always' or not:
        // Μαρία is one owner here and is not followed by her phone, which the
        // dropdown does add — so the dropdown's wordier label is cached apart.
        $this->repo->shouldReceive('labelRowsFor')->once()->with('owners', ['O001', 'O003'])->andReturn([
            (object) ['id' => 'O001', 'label' => 'Φωτεινή', 'detail' => '111', 'namesakes' => 2], // O002 is off the page
            (object) ['id' => 'O003', 'label' => 'Μαρία', 'detail' => '333', 'namesakes' => 1],
        ]);
        $this->assertSame(['O001' => 'Φωτεινή (111)', 'O003' => 'Μαρία'], $this->service->labelsOf('owners', ['O001', 'O003']));
        $this->assertSame([], $this->service->labelsOf('owners', []));
    }

    public function test_patient_options_carry_owner_in_label_and_info(): void
    {
        $this->repo->shouldReceive('labelRows')->with('patients')->andReturn([(object) ['id' => 'P001', 'label' => 'Λούνα', 'detail' => null]]);
        $this->repo->shouldReceive('withParent')->with('patients', 'owner_id', ['phone', 'email'])
            ->andReturn([(object) ['row_id' => 'P001', 'parent_id' => 'O001', 'parent_label' => 'Μαρία', 'phone' => '30690', 'email' => null]]);

        $this->assertSame([['id' => 'P001', 'label' => 'Λούνα — Μαρία',
            'info' => ['id' => 'O001', 'table' => 'owners', 'label' => 'Μαρία', 'contact' => ['30690']]]], $this->service->options('patients'));
    }

    /**
     * An appointment's label follows two links, not one: its pet's name
     * ('option_names'), and then the pet's owner through the patients table's
     * own 'option_with'. An hour on its own names nobody, and the box is
     * searched by the label, so the pet and the owner have to be in it.
     */
    public function test_appointment_options_name_the_pet_and_then_its_owner(): void
    {
        $this->repo->shouldReceive('labelRows')->with('appointments')
            ->andReturn([(object) ['id' => 'A001', 'label' => '2026-11-02 11:00:00', 'detail' => null]]);
        // Hop one: the appointment's patient (asked for with the patients table's
        // own 'contact' columns, which it hasn't got).
        $this->repo->shouldReceive('withParent')->once()->with('appointments', 'patient_id', [])
            ->andReturn([(object) ['row_id' => 'A001', 'parent_id' => 'P001', 'parent_label' => 'Λούνα']]);
        // Hop two: that patient's owner, keyed by the patient rather than by the
        // appointment — the chain is resolved per table, each once.
        $this->repo->shouldReceive('withParent')->once()->with('patients', 'owner_id', ['phone', 'email'])
            ->andReturn([(object) ['row_id' => 'P001', 'parent_id' => 'O001', 'parent_label' => 'Μαρία', 'phone' => null, 'email' => null]]);
        // Read for the dropdown's own filter, a visit's appointment field depending
        // on its patient: the pet each appointment is for.
        $this->repo->shouldReceive('columnsById')->with('appointments', ['patient_id'])
            ->andReturn(['A001' => ['patient_id' => 'P001']]);

        $options = $this->service->options('appointments');

        $this->assertSame('2026-11-02 11:00:00 — Λούνα — Μαρία', $options[0]['label']);
        $this->assertSame('P001', $options[0]['parent']);
    }

    /**
     * A field asking for 'show_contact' (a patient's own owner field) gets the
     * option itself under it: a link to the owner and their contact details,
     * the plain name without the namesake detail the label carries.
     */
    public function test_owner_options_carry_the_owner_itself(): void
    {
        // Two namesakes, so the labels carry the phone that tells them apart.
        $this->repo->shouldReceive('labelRows')->with('owners')->andReturn([
            (object) ['id' => 'O001', 'label' => 'Μαρία', 'detail' => '30690'],
            (object) ['id' => 'O002', 'label' => 'Μαρία', 'detail' => '30691'],
        ]);
        $this->repo->shouldReceive('columnsById')->with('owners', ['name', 'phone', 'email'])->andReturn([
            'O001' => ['owner_id' => 'O001', 'name' => 'Μαρία', 'phone' => '30690', 'email' => 'maria@example.com'],
            'O002' => ['owner_id' => 'O002', 'name' => 'Μαρία', 'phone' => '30691', 'email' => ''],
        ]);

        $this->assertSame([
            ['id' => 'O001', 'label' => 'Μαρία (30690)',
                'info' => ['id' => 'O001', 'table' => 'owners', 'label' => 'Μαρία', 'contact' => ['30690', 'maria@example.com']]],
            // Nothing written in the email: the line is just the name and the phone.
            ['id' => 'O002', 'label' => 'Μαρία (30691)',
                'info' => ['id' => 'O002', 'table' => 'owners', 'label' => 'Μαρία', 'contact' => ['30691']]],
        ], $this->service->options('owners'));
    }

    public function test_breed_options_carry_their_species(): void
    {
        $this->repo->shouldReceive('labelRows')->with('breeds')->andReturn([(object) ['id' => 'B001', 'label' => 'Ημίαιμο']]);
        $this->repo->shouldReceive('columnsById')->with('breeds', ['species_id'])->andReturn(['B001' => ['breed_id' => 'B001', 'species_id' => 'S001']]);

        $this->assertSame([['id' => 'B001', 'label' => 'Ημίαιμο', 'parent' => 'S001']], $this->service->options('breeds'));
    }

    /* -------------------------------------------------------- validation */

    public function test_normalize_value_per_type(): void
    {
        $fields = Registry::get('appointments')['fields'];
        $check = fn ($field, $raw) => $this->service->normalizeValue($field, 'F', $raw);

        $this->assertSame([null, null], $check(['type' => 'text'], '   '));
        $this->assertSame([null, 'The field «F» is required'], $check(['type' => 'text', 'required' => true], ''));
        $this->assertSame(['ab', null], $check(['type' => 'text'], "a\x00b\x1B"));                 // control chars stripped
        $this->assertSame(["line1\nline2", null], $check(['type' => 'textarea'], "line1\nline2"));  // newlines kept
        $this->assertSame([null, 'F: too long (max 255 characters)'], $check(['type' => 'text'], str_repeat('x', 256)));
        $this->assertSame([str_repeat('x', 10000), null], $check(['type' => 'textarea'], str_repeat('x', 10000)));
        $this->assertSame([null, 'F: invalid value'], $check(['type' => 'text'], ['array']));
        $this->assertSame([null, "F: invalid email 'nope'"], $check(['type' => 'email'], 'nope'));
        $this->assertSame(['2026-02-28', null], $check(['type' => 'date'], '2026-02-28'));
        $this->assertSame([null, "F: invalid date '2026-02-30' (expected YYYY-MM-DD)"], $check(['type' => 'date'], '2026-02-30'));
        $this->assertSame(['2026-10-20 09:00:00', null], $check(['type' => 'datetime'], '2026-10-20T09:00:00+03:00')); // local clock time kept
        $this->assertSame(['2026-10-21 10:00:00', null], $check(['type' => 'datetime'], '2026-10-21T10:00'));
        $this->assertSame([null, "F: invalid date/time 'soon'"], $check(['type' => 'datetime'], 'soon'));
        $this->assertSame(['no_show', null], $check($fields['status'], 'Δεν προσήλθε'));
        $this->assertSame(['completed', null], $check($fields['status'], 'COMPLETED'));
        $this->assertSame(['cancelled', null], $check($fields['status'], 'CANCELADA')); // Spanish label, any case
        $this->assertSame(['no_show', null], $check($fields['status'], 'No se presento')); // accents optional
        $this->assertSame(['cancelled', null], $check($fields['status'], 'ANNULLATO')); // Italian label
        $this->assertSame([null, "F: 'later' is not one of Scheduled, Completed, Cancelled, No-show"], $check($fields['status'], 'later'));

        $years = Registry::get('reminders')['fields']['every_years'];
        $this->assertSame([0, null], $check($years, ''));      // empty: the default
        $this->assertSame([50, null], $check($years, ' 50 '));
        $this->assertSame([null, 'F: must be between 0 and 50'], $check($years, '51'));
        $this->assertSame([null, 'F: must be a whole number'], $check($years, '-1'));
        $this->assertSame([null, 'F: must be a whole number'], $check($years, '1e3'));
        $this->assertSame([7, null], $check(['type' => 'integer'], 7));

        $weight = Registry::get('clinical_history')['fields']['weight_kg'];
        $this->assertSame(['12.50', null], $check($weight, '12,5'));   // a comma works too
        $this->assertSame(['0.25', null], $check($weight, '0.25'));
        $this->assertSame(['31.00', null], $check($weight, ' 31 '));
        $this->assertSame([null, null], $check($weight, ''));          // optional
        $this->assertSame([null, 'F: must be a number with at most 2 decimals'], $check($weight, '12.345'));
        $this->assertSame([null, 'F: must be a number with at most 2 decimals'], $check($weight, '-3'));
        $this->assertSame([null, 'F: must be between 0 and 9999.99'], $check($weight, '10000'));

        $this->assertSame(['306901234567', null], $check(['type' => 'phone'], '+30 (690) 123-45.67'));
        $this->assertSame([null, "F: invalid phone number '69' (digits only)"], $check(['type' => 'phone'], '69'));
        $this->assertSame([null, "F: invalid phone number '690-abc' (digits only)"], $check(['type' => 'phone'], '690-abc'));
        $this->assertSame([null, "F: invalid phone number '30+690' (digits only)"], $check(['type' => 'phone'], '30+690'));

        $this->assertSame(['094019245', null], $check(['type' => 'vat'], '094019245'));
        $this->assertSame(['094019245', null], $check(['type' => 'vat'], 'EL 094.019.245'));
        $this->assertSame([null, "F: invalid VAT number '094019246' (9 digits)"], $check(['type' => 'vat'], '094019246')); // wrong check digit
        $this->assertSame([null, "F: invalid VAT number '12345678' (9 digits)"], $check(['type' => 'vat'], '12345678'));
        $this->assertSame([null, "F: invalid VAT number '000000000' (9 digits)"], $check(['type' => 'vat'], '000000000'));
    }

    public function test_the_table_validator_checks_rules_across_fields(): void
    {
        $base = ['reminder_id' => 'R1', 'patient_id' => 'P001', 'title' => 'Εμβόλιο', 'start_date' => '2026-01-01'];
        [, $errors] = $this->service->normalize('reminders', $base + ['every_years' => '50', 'every_months' => '1']);
        $this->assertSame(['The repeat interval can be at most 50 years'], $errors);
        [$data, $errors] = $this->service->normalize('reminders', $base + ['every_months' => '3']);
        $this->assertSame([], $errors);
        $this->assertSame(3, $data['every_months']);
    }

    public function test_normalize_resolves_aliases_and_checks_dependent_choices(): void
    {
        $this->repo->shouldReceive('findIdByName')->with('species', 'Dog', [])->andReturn('S001');
        $this->repo->shouldReceive('findIdByName')->with('breeds', 'Mixed', ['species_id' => 'S001'])->andReturn('B001');
        $this->repo->shouldReceive('value')->with('breeds', 'B001', 'species_id')->andReturn('S001');

        [$data, $errors] = $this->service->normalize('patients', ['patient_id' => 'P001', 'owner_id' => 'O001', 'name' => 'Luna', 'species' => 'Dog', 'breed' => 'Mixed']);
        $this->assertSame([], $errors);
        $this->assertSame(['species_id' => 'S001', 'breed_id' => 'B001'], array_intersect_key($data, ['species_id' => 1, 'breed_id' => 1]));
    }

    public function test_end_time_must_be_after_start_time(): void
    {
        $base = ['appointment_id' => 'A1', 'patient_id' => 'P001', 'status' => 'scheduled'];
        foreach (['2026-10-20T09:00' => 1, '2026-10-20T08:30' => 1, '2026-10-20T09:15' => 0, '' => 0] as $end => $errorCount) {
            [, $errors] = $this->service->normalize('appointments', $base + ['start_time' => '2026-10-20T09:00', 'end_time' => $end]);
            $this->assertCount($errorCount, $errors, "end $end");
        }
        [, $errors] = $this->service->normalize('appointments', $base + ['start_time' => '2026-10-20T09:00', 'end_time' => '2026-10-20T08:00']);
        $this->assertSame(['«End Time» must be after «start time»'], $errors);

        app()->setLocale('el');
        [, $errors] = $this->service->normalize('appointments', $base + ['start_time' => '2026-10-20T09:00', 'end_time' => '2026-10-20T08:00']);
        $this->assertSame(['Το πεδίο «Λήξη» πρέπει να είναι μετά το «έναρξη»'], $errors);
    }

    public function test_record_ids_and_links_are_at_most_30_characters(): void
    {
        [, $errors] = $this->service->normalize('owners', ['owner_id' => str_repeat('O', 30), 'name' => 'X']);
        $this->assertSame([], $errors);
        [, $errors] = $this->service->normalize('owners', ['owner_id' => str_repeat('O', 31), 'name' => 'X']);
        $this->assertSame(['Owner Id: too long (max 30 characters)'], $errors);
        [, $errors] = $this->service->normalize('patients', ['patient_id' => 'P1', 'owner_id' => str_repeat('O', 31), 'name' => 'X', 'species_id' => 'S001']);
        $this->assertContains('Owner: too long (max 30 characters)', $errors);
    }

    public function test_future_appointments_can_only_be_scheduled_or_cancelled(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $base = ['appointment_id' => 'A1', 'patient_id' => 'P001'];
        $errors = fn (string $start, string $status) => $this->service->normalize('appointments', $base + ['start_time' => $start, 'status' => $status])[1];

        foreach (['scheduled', 'cancelled'] as $status) {
            $this->assertSame([], $errors('2026-10-22T12:15', $status), $status);
        }
        foreach (['completed', 'no_show'] as $status) {
            $this->assertSame(['«Status» can only be Scheduled / Cancelled while «start time» is in the future'], $errors('2026-10-22T12:15', $status), $status);
            $this->assertSame([], $errors('2026-10-22T11:45', $status), "$status, already started");
        }
        // An update without the start time is checked against the stored one.
        [, $e] = $this->service->normalize('appointments', $base + ['status' => 'completed'], ['start_time' => '2026-11-01 10:00:00']);
        $this->assertContains('«Status» can only be Scheduled / Cancelled while «start time» is in the future', $e);

        app()->setLocale('el');
        $this->assertSame(['Το πεδίο «Κατάσταση» μπορεί να είναι μόνο Προγραμματισμένο / Ακυρώθηκε όσο η «έναρξη» είναι στο μέλλον'], $errors('2026-10-23T09:00', 'completed'));
    }

    public function test_normalize_reports_unknown_names_missing_fields_and_wrong_breeds(): void
    {
        $this->repo->shouldReceive('findIdByName')->andReturn(null);
        [, $errors] = $this->service->normalize('patients', ['patient_id' => 'P001', 'species' => 'Unicorn']);
        $this->assertContains("Unknown species 'Unicorn'", $errors);
        $this->assertContains('The field «Owner» is required', $errors);
        $this->assertContains('The field «Name» is required', $errors);

        $this->repo->shouldReceive('value')->with('breeds', 'B020', 'species_id')->andReturn('S002');
        [, $errors] = $this->service->normalize('patients', ['patient_id' => 'P1', 'owner_id' => 'O1', 'name' => 'X', 'species_id' => 'S001', 'breed_id' => 'B020']);
        $this->assertSame(['«Breed» does not belong to the selected «species»'], $errors);
    }

    /**
     * A field the clinic only reads (the Registry's `readonly`: an entry's paid
     * amount and its status, which only a payment moves): what the request says
     * of it is dropped — a new record takes the field's own default and a saved
     * one keeps what the books put there.
     */
    public function test_a_read_only_field_is_never_taken_from_the_request(): void
    {
        $typed = ['entry_id' => 'E001', 'kind' => 'income', 'entry_date' => '2026-10-15', 'category' => 'services',
            'description' => 'Visit', 'amount' => '40', 'paid_amount' => '40.00', 'status' => 'paid'];

        [$data, $errors] = $this->service->normalize('ledger_entries', $typed);
        $this->assertSame([], $errors);
        $this->assertSame('0.00', $data['paid_amount']);
        $this->assertSame('unpaid', $data['status']);

        [$data] = $this->service->normalize('ledger_entries', $typed, ['paid_amount' => '10.00', 'status' => 'partly']);
        $this->assertSame('10.00', $data['paid_amount']);
        $this->assertSame('partly', $data['status']);

        // And it is required all the same: nothing is left for the row to be saved without.
        [$data, $errors] = $this->service->normalize('ledger_entries', ['entry_id' => 'E001', 'kind' => 'income',
            'entry_date' => '2026-10-15', 'category' => 'services', 'description' => 'Visit', 'amount' => '40']);
        $this->assertSame([], $errors);
        $this->assertSame('unpaid', $data['status']);
    }

    /* ------------------------------------------- create, update, delete */

    public function test_create_ignores_a_client_id_and_unknown_fields(): void
    {
        Event::fake([RecordSaved::class]);
        $this->repo->shouldReceive('insertWithNewId')->once()->with('owners', ['name' => 'Νέος'])->andReturn('O007');
        $this->repo->shouldReceive('find')->with('owners', 'O007')->andReturn(['owner_id' => 'O007', 'name' => 'Νέος']);

        $this->assertSame(['id' => 'O007', 'data' => ['owner_id' => 'O007', 'name' => 'Νέος']],
            $this->service->create('owners', ['owner_id' => 'O999', 'name' => 'Νέος', 'is_admin' => true]));
        Event::assertDispatched(RecordSaved::class, fn (RecordSaved $e) => [$e->table, $e->id] === ['owners', 'O007']);
    }

    public function test_create_throws_422_with_all_validation_errors(): void
    {
        Event::fake([RecordSaved::class]);
        $this->repo->shouldNotReceive('insertWithNewId');
        try {
            $this->service->create('owners', ['email' => 'bad']);
            $this->fail('expected RecordException');
        } catch (RecordException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame(["Email: invalid email 'bad'", 'The field «Name» is required'], $e->errors);
        }
        Event::assertNotDispatched(RecordSaved::class);
    }

    public function test_create_turns_database_errors_into_messages(): void
    {
        $this->repo->shouldReceive('insertWithNewId')->andThrow($this->queryException(1406));
        $this->expectExceptionObject(new RecordException(['A value is too long for its field.']));
        $this->service->create('owners', ['name' => 'X']);
    }

    public function test_update_keeps_the_id_and_404s_on_unknown_records(): void
    {
        Event::fake([RecordSaved::class]);
        $this->repo->shouldReceive('find')->with('owners', 'O001')->andReturn(['owner_id' => 'O001', 'name' => 'Old'], ['owner_id' => 'O001', 'name' => 'New']);
        $this->repo->shouldReceive('update')->once()->with('owners', 'O001', ['name' => 'New'])->andReturn(1);
        $this->assertSame('New', $this->service->update('owners', 'O001', ['owner_id' => 'O999', 'name' => 'New'])['name']);
        Event::assertDispatched(RecordSaved::class, fn (RecordSaved $e) => [$e->table, $e->id] === ['owners', 'O001']);

        $this->repo->shouldReceive('find')->with('owners', 'O404')->andReturn(null);
        try {
            $this->service->update('owners', 'O404', ['name' => 'x']);
            $this->fail('expected 404');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    /**
     * The status alone decides it [249]: a scheduled appointment goes whenever
     * it was, an hour that has passed not turning a booking nobody kept into a
     * record of anything, while what the clinic **did** — completed, cancelled,
     * no-show — is kept whatever its hour.
     */
    public function test_only_scheduled_appointments_can_be_deleted(): void
    {
        $this->travelTo('2026-10-22 12:00:00');
        $rows = [
            'A1' => ['appointment_id' => 'A1', 'status' => 'scheduled', 'start_time' => '2026-10-22 12:30:00'],
            'A2' => ['appointment_id' => 'A2', 'status' => 'scheduled', 'start_time' => '2026-10-22 11:30:00'], // started
            'A3' => ['appointment_id' => 'A3', 'status' => 'cancelled', 'start_time' => '2026-11-01 10:00:00'],
            'A4' => ['appointment_id' => 'A4', 'status' => 'completed', 'start_time' => '2026-10-20 10:00:00'],
        ];
        foreach ($rows as $id => $row) {
            $this->repo->shouldReceive('find')->with('appointments', $id)->andReturn($row);
        }
        foreach (['A1', 'A2'] as $id) {
            $this->repo->shouldReceive('delete')->once()->with('appointments', $id)->andReturn(1);
            $this->service->delete('appointments', $id);
        }

        foreach (['A3', 'A4'] as $id) {
            try {
                $this->service->delete('appointments', $id);
                $this->fail("$id should not be deletable");
            } catch (RecordException $e) {
                $this->assertSame(409, $e->status);
                $this->assertSame(['Only scheduled appointments can be deleted.'], $e->errors);
            }
        }
        $this->repo->shouldReceive('find')->with('appointments', 'A404')->andReturn(null);
        $this->expectExceptionObject(RecordException::notFound());
        $this->service->delete('appointments', 'A404');
    }

    public function test_delete_preview_follows_every_cascading_link_but_set_null_ones(): void
    {
        $links = [
            'patients|owner_id|O001' => ['P001', 'P002'],
            'reminders|patient_id|P001,P002' => ['R001'],
            'medications|patient_id|P001,P002' => ['T001', 'T002'],
            'attachments|patient_id|P001,P002' => ['attachments/a.pdf', 'attachments/b.jpg'],
            // 'set null' links: what was done and what was charged are not deleted with
            // the pet, so neither they nor anything below them is ever asked about.
            'appointments|patient_id|P001,P002' => ['A001', 'A002', 'A003'],
            'clinical_history|patient_id|P001,P002' => ['H001'],
            'charges|record_id|H001' => ['G001'],
        ];
        $asked = [];
        $this->repo->shouldReceive('pluckWhereIn')->andReturnUsing(function ($table, $column, $values) use ($links, &$asked) {
            $asked[] = "$table|$column";

            return $links["$table|$column|".implode(',', $values)] ?? [];
        });

        $this->assertSame(['counts' => ['patients' => 2, 'reminders' => 1, 'medications' => 2], 'files' => 2],
            $this->service->deletePreview('owners', 'O001'));
        foreach (['appointments|patient_id', 'clinical_history|patient_id', 'charges|record_id'] as $never) {
            $this->assertNotContains($never, $asked);
        }
    }

    /**
     * Deleting a pet leaves what was done and what was charged, each row keeping
     * the pet's name in the words a dropdown offered it in — and keeping it
     * **before** the delete, since afterwards there is nothing left to read it
     * from.
     */
    public function test_delete_leaves_the_name_of_what_a_row_was_about(): void
    {
        Event::fake([RecordDeleted::class]);
        $this->repo->shouldReceive('labelRowsFor')->with('patients', ['P001'])
            ->andReturn([(object) ['id' => 'P001', 'label' => 'Λούνα', 'namesakes' => 1]]);
        $this->repo->shouldReceive('parentLabels')->with('patients', 'owner_id', ['P001'])
            ->andReturn(['P001' => 'Μαρία Παπαδοπούλου']);
        $kept = ['P001' => 'Λούνα — Μαρία Παπαδοπούλου'];
        // Both tables that keep a pet's name, and nothing else: a reminder goes with
        // the pet, so it has nothing to remember it by.
        $this->repo->shouldReceive('keepNames')->once()->with('appointments', 'patient_id', 'patient_name', $kept)->ordered();
        $this->repo->shouldReceive('keepNames')->once()->with('clinical_history', 'patient_id', 'patient_name', $kept)->ordered();
        $this->repo->shouldReceive('delete')->once()->with('patients', 'P001')->andReturn(1)->ordered();

        $this->service->delete('patients', 'P001');
    }

    /**
     * An animal in hospital is not deleted — nor its owner, whom it would go
     * with — and the refusal names it and writes nothing.
     */
    public function test_an_animal_in_hospital_is_not_deleted_nor_its_owner(): void
    {
        $this->repo->shouldReceive('linkedIds')->with('hospitalizations', 'patient_id', ['P001'], ['status' => 'in'])->andReturn(['P001']);
        $this->repo->shouldReceive('nameOf')->with('patients', 'P001')->andReturn('Λούνα');
        $this->repo->shouldReceive('pluckWhereIn')->with('patients', 'owner_id', ['O001'], 'patient_id')->andReturn(['P001']);
        $this->repo->shouldNotReceive('delete');
        $this->repo->shouldNotReceive('keepNames');

        foreach ([['patients', 'P001'], ['owners', 'O001']] as [$table, $id]) {
            try {
                $this->service->delete($table, $id);
                $this->fail("$table deleted");
            } catch (RecordException $e) {
                $this->assertSame(409, $e->status);
                $this->assertSame(['Λούνα is in hospital right now. Discharge it before deleting it.'], $e->errors);
            }
        }
    }

    public function test_delete_reports_the_files_to_remove(): void
    {
        Event::fake([RecordDeleted::class]);
        $this->repo->shouldReceive('pluckWhereIn')->with('attachments', 'patient_id', ['P001'], 'path')->andReturn(['attachments/a.pdf']);
        $this->repo->shouldReceive('delete')->once()->with('patients', 'P001')->andReturn(1);
        $this->service->delete('patients', 'P001');
        Event::assertDispatched(RecordDeleted::class, fn (RecordDeleted $e) => [$e->table, $e->id, $e->files] === ['patients', 'P001', ['attachments/a.pdf']]);
    }

    public function test_delete_maps_outcomes_to_statuses(): void
    {
        $this->repo->shouldReceive('delete')->with('owners', 'O001')->andReturn(1);
        $this->service->delete('owners', 'O001');

        $this->repo->shouldReceive('delete')->with('owners', 'O404')->andReturn(0);
        $this->repo->shouldReceive('delete')->with('owners', 'O002')->andThrow($this->queryException(1451));
        foreach (['O404' => 404, 'O002' => 409] as $id => $status) {
            try {
                $this->service->delete('owners', $id);
                $this->fail("expected $status");
            } catch (RecordException $e) {
                $this->assertSame($status, $e->status);
            }
        }
    }

    public function test_show_and_first_id(): void
    {
        $this->repo->shouldReceive('find')->with('owners', 'O404')->andReturn(null);
        $this->expectException(RecordException::class);
        $this->service->show('owners', 'O404');
    }

    public function test_first_id_prefers_active_only_where_there_is_a_status(): void
    {
        $this->repo->shouldReceive('firstId')->with('veterinarians', true)->andReturn('V002');
        $this->repo->shouldReceive('firstId')->with('owners', false)->andReturn('O001');
        $this->assertSame('V002', $this->service->firstId('veterinarians'));
        $this->assertSame('O001', $this->service->firstId('owners'));
    }

    /** Asked once per table for the request: a 'default_first' field asks it per row. */
    public function test_the_first_record_is_asked_for_once_but_an_empty_table_is_asked_again(): void
    {
        $this->repo->shouldReceive('firstId')->with('veterinarians', true)->once()->andReturn('V002');
        // Assigned first: two identical calls are one value to PHPStan.
        $asked = [$this->service->firstId('veterinarians'), $this->service->firstId('veterinarians')];
        $this->assertSame(['V002', 'V002'], $asked); // the repository was asked once (above)

        // No answer is not an answer to keep: the clinic may get its first record
        // in this very request.
        $this->repo->shouldReceive('firstId')->with('products', false)->twice()->andReturn(null);
        $this->assertSame([null, null], [$this->service->firstId('products'), $this->service->firstId('products')]);
    }

    /* --------------------------------------------- a link that fills itself in */

    /** An appointment saved without a room takes the clinic's first one. */
    public function test_an_empty_room_takes_the_clinics_first(): void
    {
        $base = ['appointment_id' => 'A1', 'patient_id' => 'P001', 'status' => 'scheduled', 'start_time' => '2026-11-02T10:00'];

        foreach ([$base, $base + ['room_id' => ''], $base + ['room_id' => null]] as $i => $input) {
            [$data, $errors] = $this->service->normalize('appointments', $input);
            $this->assertSame([], $errors, "input $i");
            $this->assertSame('W001', $data['room_id'], "input $i");
        }
        // A room that was named is the room that is kept.
        [$data] = $this->service->normalize('appointments', $base + ['room_id' => 'W009']);
        $this->assertSame('W009', $data['room_id']);
    }

    /**
     * A partial update of another field must not move a saved appointment: an
     * empty box means "the one it has", and only then the clinic's first.
     */
    public function test_a_stored_room_is_never_replaced_by_the_first_one(): void
    {
        $stored = ['appointment_id' => 'A1', 'patient_id' => 'P001', 'status' => 'scheduled',
            'start_time' => '2026-11-02 10:00:00', 'room_id' => 'W007'];

        [$data] = $this->service->normalize('appointments', ['status' => 'cancelled'], $stored);
        $this->assertSame('W007', $data['room_id']);

        [$data] = $this->service->normalize('appointments', ['room_id' => ''], $stored);
        $this->assertSame('W007', $data['room_id']);
    }

    /** No room at all: then it really is required, and says so. */
    public function test_a_clinic_with_no_rooms_is_told_the_room_is_required(): void
    {
        $this->repo->shouldReceive('firstId')->with('rooms', false)->andReturn(null);

        [$data, $errors] = $this->service->normalize('appointments',
            ['appointment_id' => 'A1', 'patient_id' => 'P001', 'status' => 'scheduled', 'start_time' => '2026-11-02T10:00']);
        $this->assertArrayNotHasKey('room_id', $data);
        $this->assertContains('The field «Room» is required', $errors);
    }

    /* ----------------------------------------- a list that keeps its first */

    public function test_the_first_room_cannot_be_deleted_however_many_there_are(): void
    {
        // The room an empty box falls back to (firstId), not merely the last one
        // left: a clinic with five rooms still can't delete this one.
        $this->repo->shouldReceive('find')->with('rooms', 'W001')->andReturn(['room_id' => 'W001', 'name' => 'Room 1']);
        $this->repo->shouldReceive('firstId')->with('rooms', false)->andReturn('W001');
        $this->repo->shouldNotReceive('count');
        $this->repo->shouldNotReceive('delete');

        try {
            $this->service->delete('rooms', 'W001');
            $this->fail('expected 409');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame(['The first room is the one an appointment is put in when no room is chosen, '
                ."so it can't be deleted. Rename it instead, or delete one of the others."], $e->errors);
        }
    }

    public function test_a_later_room_is_deleted_as_usual_and_an_unknown_one_is_a_404(): void
    {
        Event::fake([RecordDeleted::class]);
        $this->repo->shouldReceive('find')->with('rooms', 'W002')->andReturn(['room_id' => 'W002', 'name' => 'Χειρουργείο']);
        $this->repo->shouldReceive('firstId')->with('rooms', false)->andReturn('W001');
        $this->repo->shouldReceive('delete')->once()->with('rooms', 'W002')->andReturn(1);
        $this->service->delete('rooms', 'W002');

        // The row is read first, so an unknown code is still a 404 and not the 409.
        $this->repo->shouldReceive('find')->with('rooms', 'W404')->andReturn(null);
        try {
            $this->service->delete('rooms', 'W404');
            $this->fail('expected 404');
        } catch (RecordException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    /* ------------------------------------------------------------- warnings */

    public function test_warnings_are_the_tables_warners_and_nothing_without_one(): void
    {
        $row = ['appointment_id' => 'A001', 'room_id' => 'W001', 'status' => 'scheduled'];
        $warner = Mockery::mock(AppointmentService::class);
        $warner->shouldReceive('rowWarnings')->once()->with($row)->andReturn(['taken']);
        app()->instance(AppointmentService::class, $warner);

        $this->assertSame(['taken'], $this->service->warnings('appointments', $row));
        // A table nothing is ever said about asks nothing of anybody.
        $this->assertSame([], $this->service->warnings('owners', ['owner_id' => 'O001']));
    }

    public function test_fold_lowercases_and_strips_greek_accents(): void
    {
        $this->assertSame('θηλυκο', RecordService::fold('ΘΗΛΥΚΟ'));
        $this->assertSame('θηλυκο', RecordService::fold('Θηλυκό'));
        $this->assertSame('αεηιιουυωσ', RecordService::fold('ΆέήίϊόύϋώΣ'));
        $this->assertSame('σοφια', RecordService::fold('Σοφία'));
    }
}
