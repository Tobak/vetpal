<?php

namespace Tests\Unit\Services;

use App\Events\Acted;
use App\Repositories\ClinicInvitationRepository;
use App\Repositories\ForumRepository;
use App\Repositories\RecordRepository;
use App\Repositories\UserRepository;
use App\Services\QuickStartService;
use App\Services\ReferenceDataService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class QuickStartServiceTest extends TestCase
{
    /** @var MockInterface&RecordRepository */
    private RecordRepository $records;

    /** @var MockInterface&UserRepository */
    private UserRepository $users;

    /** @var MockInterface&ClinicInvitationRepository */
    private ClinicInvitationRepository $invitations;

    /** @var MockInterface&ForumRepository */
    private ForumRepository $forum;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::set(7);
        $this->records = Mockery::mock(RecordRepository::class);
        $this->users = Mockery::mock(UserRepository::class);
        $this->invitations = Mockery::mock(ClinicInvitationRepository::class);
        $this->forum = Mockery::mock(ForumRepository::class);
        $this->records->shouldReceive('transaction')->andReturnUsing(fn ($work) => $work());
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    private function service(): QuickStartService
    {
        return new QuickStartService($this->records, $this->users, $this->invitations, $this->forum);
    }

    /** A step is done when its table has a row; the people step by a colleague or an invitation. */
    public function test_steps_are_ticked_off_by_what_the_clinic_has(): void
    {
        foreach (QuickStartService::STEPS as $table) {
            $this->records->shouldReceive('count')->with($table)->andReturn($table === 'veterinarians' ? 2 : 0);
        }
        $this->users->shouldReceive('peopleOf')->with(7)->andReturn([]);
        $this->invitations->shouldReceive('pending')->with(7)->andReturn([(object) ['id' => 1]]);
        $this->records->shouldReceive('columnsById')->andReturn([]);

        $this->forum->shouldReceive('hasWritten')->with(9)->andReturn(true);

        $state = $this->service()->state('el', 9);
        $this->assertTrue($state['steps']['forum'], 'hello said by the person reading');

        $this->assertTrue($state['steps']['vets']);
        $this->assertFalse($state['steps']['patients']);
        $this->assertTrue($state['steps']['people']);
        $this->assertSame(['materials', 'services', 'breeds'], array_keys($state['kits']));
        $this->assertGreaterThan(20, $state['kits']['materials']);
        $all = array_sum(array_map(fn ($s) => 1 + count($s[1]), ReferenceDataService::data()));
        $this->assertSame($all, $state['kits']['breeds'], 'no species: every species, each with every breed');
    }

    /** Named in the page's language, at that country's VAT, leaving out what is there in any case or accent. */
    public function test_materials_are_added_in_the_language_leaving_out_what_is_there(): void
    {
        Event::fake([Acted::class]);
        $this->records->shouldReceive('columnsById')->with('products', ['name'])
            ->andReturn(['M001' => ['name' => 'VACUNA ANTIRRÁBICA']]);
        $added = [];
        $this->records->shouldReceive('insertWithNewId')->with('products', Mockery::on(function ($row) use (&$added) {
            $added[$row['name']] = $row;

            return true;
        }))->andReturn('M');

        $count = $this->service()->add('materials', 'es');

        $this->assertSame(count($added), $count);
        $this->assertArrayNotHasKey('Vacuna antirrábica', $added);
        $amoxicillin = $added['Amoxicilina/ácido clavulánico, comprimidos'];
        $this->assertSame(['medicine', 'comprimido', 'yes', 21], [$amoxicillin['category'], $amoxicillin['unit'], $amoxicillin['antimicrobial'], $amoxicillin['vat_rate']]);
        $this->assertNotContains('controlled', array_column($added, 'category'));
        Event::assertDispatched(Acted::class, fn (Acted $e) => $e->action === 'starter_added' && $e->table === 'products' && $e->detail === "+$count");
    }

    /** English names no country: the Registry's default VAT. A service starts at no price. */
    public function test_services_in_english_keep_the_default_vat_and_start_at_zero(): void
    {
        Event::fake([Acted::class]);
        $this->records->shouldReceive('columnsById')->with('services', ['name'])->andReturn([]);
        $rows = [];
        $this->records->shouldReceive('insertWithNewId')->with('services', Mockery::on(function ($row) use (&$rows) {
            $rows[] = $row;

            return true;
        }))->andReturn('C');

        $this->service()->add('services', 'en');

        $this->assertSame(['name' => 'Consultation', 'price' => '0.00', 'vat_rate' => 24], $rows[0]);
    }

    /** Nothing missing: nothing written and nothing logged. */
    public function test_a_list_already_there_adds_nothing(): void
    {
        Event::fake([Acted::class]);
        $data = require database_path('data/starter_data.php');
        $this->records->shouldReceive('columnsById')->with('services', ['name'])
            ->andReturn(array_map(fn ($names) => ['name' => $names[0]], $data['services']));
        $this->records->shouldNotReceive('insertWithNewId');

        $this->assertSame(0, $this->service()->add('services', 'el'));
        Event::assertNotDispatched(Acted::class);
    }

    /**
     * Breeds go to the clinic's species, found by either name, and only the
     * ones it has not got under any of the four names.
     */
    public function test_breeds_go_to_the_species_the_clinic_has(): void
    {
        Event::fake([Acted::class]);
        $this->records->shouldReceive('columnsById')->with('species', ['name', 'name_en'])
            ->andReturn(['S001' => ['name' => 'Σκύλος', 'name_en' => 'Dog'], 'S004' => ['name' => 'Gatos', 'name_en' => null]]);
        $this->records->shouldReceive('columnsById')->with('breeds', ['species_id', 'name', 'name_en'])
            ->andReturn([
                'B001' => ['species_id' => 'S001', 'name' => 'Ημίαιμο', 'name_en' => 'Mixed'],
                'B002' => ['species_id' => 'S001', 'name' => 'cane corso', 'name_en' => null],
            ]);
        $species = [];
        // Recorded as it is answered, which happens once a call (a matcher may run more often).
        $this->records->shouldReceive('insertWithNewId')->with('species', Mockery::type('array'))
            ->andReturnUsing(function (string $table, array $row) use (&$species) {
                $species[] = $row;

                return 'S1'.str_pad((string) count($species), 2, '0', STR_PAD_LEFT);
            });
        $rows = [];
        $this->records->shouldReceive('insertWithNewId')->with('breeds', Mockery::on(function ($row) use (&$rows) {
            $rows[] = $row;

            return true;
        }))->andReturn('B');

        $count = $this->service()->add('breeds', 'el');
        $this->assertSame(count($species) + count($rows), $count);

        $dogs = array_column(array_filter($rows, fn ($r) => $r['species_id'] === 'S001'), 'name');
        $this->assertContains('Ισπανικό Γκάλγκο', $dogs);
        $this->assertContains('Κρητικός Ιχνηλάτης', $dogs);
        $this->assertNotContains('Ημίαιμο', $dogs);
        $this->assertNotContains('Κάνε Κόρσο', $dogs, 'there under its own name');
        $this->assertContains(['species_id' => 'S001', 'name' => 'Ισπανικό Γκάλγκο', 'name_en' => 'Spanish Greyhound'], $rows);

        // «Gatos» is no name the list knows, so a cat is a species the clinic has not got:
        // written first, and its breeds hang off the id it was given. So do the species new since.
        $this->assertNotContains('Dog', array_column($species, 'name_en'));
        $this->assertSame(['name' => 'Γάτα', 'name_en' => 'Cat'], $species[0]);
        $this->assertContains(['name' => 'Άλογο', 'name_en' => 'Horse'], $species);
        $this->assertContains(['name' => 'Περσική', 'name_en' => 'Persian', 'species_id' => 'S101'], $rows);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('_of', $row);
        }
    }

    public function test_hide_writes_the_persons_own_row(): void
    {
        $this->users->shouldReceive('setQuickStartHidden')->once()->with(9, true);

        $this->service()->hide(9, true);
    }
}
