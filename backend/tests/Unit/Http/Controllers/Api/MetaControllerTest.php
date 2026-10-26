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
}
