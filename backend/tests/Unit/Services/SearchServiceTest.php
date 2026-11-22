<?php

namespace Tests\Unit\Services;

use App\Services\RecordService;
use App\Services\SearchService;
use App\Services\StockService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class SearchServiceTest extends TestCase
{
    private MockInterface&RecordService $records;

    private MockInterface&StockService $stock;

    private SearchService $search;

    protected function setUp(): void
    {
        parent::setUp();
        $this->records = Mockery::mock(RecordService::class);
        $this->stock = Mockery::mock(StockService::class);
        $this->stock->shouldReceive('scan')->andReturnNull()->byDefault(); // not a pack's barcode
        $this->search = new SearchService($this->records, $this->stock);
    }

    /** What StockService::scan answers about a pack, with the clinic's material and lot where it has them. */
    private function pack(?array $product, ?array $batch, ?string $lot = null): array
    {
        return ['gtin' => '05012345678900', 'lot' => $lot, 'expiry' => null, 'serial' => null, 'product' => $product, 'batch' => $batch];
    }

    public function test_a_packs_lot_and_material_come_first_and_are_not_said_twice(): void
    {
        $this->stock->shouldReceive('scan')->with('0105012345678900'.'10AB12')->andReturn($this->pack(
            ['product_id' => 'M001', 'name' => 'Rabies vaccine', 'unit' => null],
            ['batch_id' => 'L001', 'lot_number' => 'AB12', 'expiry_date' => null, 'quantity' => 3],
            'AB12',
        ));
        $this->records->shouldReceive('search')->andReturnUsing(fn (string $table) => match ($table) {
            'products' => [['id' => 'M001', 'label' => 'Rabies vaccine']],
            'owners' => [['id' => 'O001', 'label' => 'Μαρία']],
            default => [],
        });

        $found = $this->search->results('0105012345678900'.'10AB12');

        $this->assertSame([
            ['table' => 'stock_batches', 'id' => 'L001', 'label' => 'AB12 — Rabies vaccine'],
            ['table' => 'products', 'id' => 'M001', 'label' => 'Rabies vaccine'],
            ['table' => 'owners', 'id' => 'O001', 'label' => 'Μαρία'],
        ], $found['hits']);
        $this->assertSame('AB12', $found['pack']['lot']);
    }

    public function test_a_pack_the_clinic_has_nothing_of_is_handed_back_with_no_hits(): void
    {
        $this->stock->shouldReceive('scan')->with('5012345678900')->andReturn($this->pack(null, null));
        $this->records->shouldReceive('search')->andReturn([]);

        $found = $this->search->results('5012345678900');

        $this->assertSame([], $found['hits']);
        $this->assertNull($found['pack']['product']);
    }

    /** A barcode on no material, whose lot is in under another: the lot, found by its number. */
    public function test_a_packs_lot_is_found_by_its_number_where_no_material_has_the_barcode(): void
    {
        $this->stock->shouldReceive('scan')->andReturn($this->pack(null, null, 'AB12'));
        $this->stock->shouldReceive('batchesWithLot')->once()->with('AB12', SearchService::PER_TABLE)
            ->andReturn([['batch_id' => 'L001', 'lot_number' => 'AB12', 'product_id' => 'M001', 'name' => 'Gauze']]);
        $this->records->shouldReceive('search')->andReturn([]);

        $this->assertSame([['table' => 'stock_batches', 'id' => 'L001', 'label' => 'AB12 — Gauze']],
            $this->search->results('0105012345678900'.'10AB12')['hits']);
    }

    public function test_a_known_material_s_pack_asks_for_no_lot_elsewhere(): void
    {
        $this->stock->shouldReceive('scan')->andReturn($this->pack(['product_id' => 'M001', 'name' => 'Rabies vaccine', 'unit' => null], null, 'NEW1'));
        $this->stock->shouldNotReceive('batchesWithLot');
        $this->records->shouldReceive('search')->andReturn([]);

        $this->assertSame([['table' => 'products', 'id' => 'M001', 'label' => 'Rabies vaccine']],
            $this->search->results('0105012345678900'.'10NEW1')['hits']);
    }

    public function test_what_is_not_a_pack_has_no_pack(): void
    {
        $this->records->shouldReceive('search')->andReturn([]);

        $this->assertSame(['hits' => [], 'pack' => null], $this->search->results('Λούνα'));
    }

    public function test_one_letter_reads_no_pack_either(): void
    {
        $this->stock->shouldNotReceive('scan');
        $this->records->shouldNotReceive('search');

        $this->assertSame(['hits' => [], 'pack' => null], $this->search->results('5'));
    }

    public function test_it_asks_every_table_it_looks_in_and_keeps_their_order(): void
    {
        $asked = [];
        $this->records->shouldReceive('search')
            ->times(count(SearchService::TABLES))
            ->andReturnUsing(function (string $table, string $q, int $limit) use (&$asked) {
                $asked[] = [$table, $q, $limit];

                return [['id' => strtoupper($table[0]).'001', 'label' => 'A '.$table]];
            });

        $hits = $this->search->search('Λού');

        $this->assertSame(SearchService::TABLES, array_column($asked, 0));
        $this->assertSame(['Λού'], array_unique(array_column($asked, 1)));
        $this->assertSame([SearchService::PER_TABLE], array_unique(array_column($asked, 2)));
        // The tables' own order is the order they are shown in.
        $this->assertSame(SearchService::TABLES, array_column($hits, 'table'));
    }

    public function test_a_hit_names_its_table_its_id_and_its_label_and_nothing_else(): void
    {
        $this->records->shouldReceive('search')
            ->andReturnUsing(fn (string $table) => $table === 'patients'
                ? [['id' => 'P001', 'label' => 'Λούνα — Μαρία Παπαδοπούλου']]
                : []);

        $this->assertSame([['table' => 'patients', 'id' => 'P001', 'label' => 'Λούνα — Μαρία Παπαδοπούλου']],
            $this->search->search('Λού'));
    }

    public function test_one_letter_asks_nothing_at_all(): void
    {
        $this->records->shouldNotReceive('search');

        $this->assertSame([], $this->search->search('Λ'));
        $this->assertSame([], $this->search->search(''));
        $this->assertSame([], $this->search->search('  '));
    }

    public function test_what_was_typed_is_trimmed_before_it_is_looked_for(): void
    {
        $this->records->shouldReceive('search')->with(Mockery::any(), 'Λού', Mockery::any())->andReturn([]);

        $this->assertSame([], $this->search->search("  Λού \n"));
    }
}
