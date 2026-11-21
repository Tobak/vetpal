<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\MetaController;
use App\Services\RecordService;
use App\Support\Registry;
use Tests\TestCase;

class MetaControllerTest extends TestCase
{
    public function test_describes_every_registry_table_with_its_children(): void
    {
        $data = (new MetaController)()->getData(true);

        $this->assertSame(array_keys(Registry::TABLES), array_keys($data['tables']));
        $this->assertSame(RecordService::PAGE_SIZE, $data['pageSize']);
        $this->assertSame(Registry::children('patients'), $data['tables']['patients']['children']);
        $this->assertSame(Registry::TABLES['patients']['fields'], $data['tables']['patients']['fields']);
    }

    /**
     * A table's validator, warner, describer and locker are class names of ours: the
     * browser is told what a field is, never what runs behind it.
     */
    public function test_no_class_name_of_ours_is_handed_to_the_browser(): void
    {
        $data = (new MetaController)()->getData(true);

        foreach ($data['tables'] as $table => $m) {
            foreach (['validator', 'warner', 'describer', 'locker'] as $ours) {
                $this->assertArrayNotHasKey($ours, $m, "$table: $ours");
            }
            // The occupant is a class **and** a label: the label goes over and
            // the class stays here, so what arrives is the one key and no other.
            $this->assertSame(isset($m['occupant']) ? ['label'] : [], array_keys($m['occupant'] ?? []), "$table: occupant");
        }
        // And the keys they sit under really are in the Registry, or this
        // passes by looking for nothing (the books' entry has all three).
        foreach (['validator', 'describer'] as $ours) {
            $this->assertArrayHasKey($ours, Registry::TABLES['ledger_entries']);
        }
        $this->assertArrayHasKey('warner', Registry::TABLES['appointments']);
        $this->assertArrayHasKey('locker', Registry::TABLES['veterinarians']);
    }

    /**
     * The describer leaves a plain flag behind it, which the browser does need:
     * this table's display column is said by the server in the reader's own
     * language, so a list of it has to be read again when the language changes
     * (shared/record-table.ts). A class name still never goes over, which the
     * test above holds.
     */
    public function test_a_described_table_says_so_without_naming_the_class(): void
    {
        $data = (new MetaController)()->getData(true);

        $this->assertTrue($data['tables']['ledger_entries']['described']);
        // And only where there is one to say it of.
        $this->assertArrayNotHasKey('described', $data['tables']['patients']);
    }

    /**
     * The cages' «In it now» column: the browser is handed its title, in
     * English like every other string of the metadata, and nothing of the
     * class that answers it (the ward's own service).
     */
    public function test_the_occupant_column_hands_over_its_title_alone(): void
    {
        $data = (new MetaController)()->getData(true);

        $this->assertSame(Registry::TABLES['cages']['occupant']['label'], $data['tables']['cages']['occupant']['label']);
        $this->assertArrayNotHasKey('by', $data['tables']['cages']['occupant']);
        // And only where there is one to say it of.
        $this->assertArrayNotHasKey('occupant', $data['tables']['patients']);
    }
}
