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
     * A table's validator, warner and describer are class names of ours: the
     * browser is told what a field is, never what runs behind it.
     */
    public function test_no_class_name_of_ours_is_handed_to_the_browser(): void
    {
        $data = (new MetaController)()->getData(true);

        foreach ($data['tables'] as $table => $m) {
            foreach (['validator', 'warner', 'describer'] as $ours) {
                $this->assertArrayNotHasKey($ours, $m, "$table: $ours");
            }
        }
        // And the keys they sit under really are in the Registry, or this
        // passes by looking for nothing (the books' entry has all three).
        foreach (['validator', 'describer'] as $ours) {
            $this->assertArrayHasKey($ours, Registry::TABLES['ledger_entries']);
        }
        $this->assertArrayHasKey('warner', Registry::TABLES['appointments']);
    }
}
