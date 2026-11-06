<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RecordService;
use App\Support\Registry;
use Illuminate\Http\JsonResponse;

/** GET /meta — the table definitions the Angular app builds its lists and forms from. */
class MetaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tables = [];
        foreach (Registry::TABLES as $name => $m) {
            // The validator, the warner and the describer are server-side class
            // names: not for the browser.
            $tables[$name] = array_diff_key($m, ['validator' => true, 'warner' => true, 'describer' => true])
                + ['children' => Registry::children($name)];
        }

        return response()->json(['tables' => $tables, 'pageSize' => RecordService::PAGE_SIZE]);
    }
}
