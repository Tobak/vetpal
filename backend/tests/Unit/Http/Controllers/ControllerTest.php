<?php

namespace Tests\Unit\Http\Controllers;

use App\Http\Controllers\Controller;
use ReflectionClass;
use Tests\TestCase;

class ControllerTest extends TestCase
{
    public function test_is_an_abstract_base_class(): void
    {
        $this->assertTrue((new ReflectionClass(Controller::class))->isAbstract());
    }
}
