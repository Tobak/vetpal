<?php

namespace Tests\Unit\Services;

use App\Services\RecordService;
use App\Services\SearchService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class SearchServiceTest extends TestCase
{
    private MockInterface&RecordService $records;

    private SearchService $search;

    protected function setUp(): void
    {
        parent::setUp();
        $this->records = Mockery::mock(RecordService::class);
        $this->search = new SearchService($this->records);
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
