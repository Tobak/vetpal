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
            // names: not for the browser. The describer leaves a plain flag
            // behind it, because the app has to know that this table's display
            // column is **said by the server in the reader's language** and so
            // has to be read again when the language changes — everything else
            // a list draws is translated in the browser and follows by itself.
            //
            // The 'occupant' is a class name **and** a label: the class stays
            // here and the title of the column goes over, in English like every
            // other string of the metadata, for the browser to translate.
            $tables[$name] = array_diff_key($m, ['validator' => true, 'warner' => true, 'describer' => true, 'occupant' => true])
                + ['children' => Registry::children($name)]
                + (isset($m['describer']) ? ['described' => true] : [])
                + (isset($m['occupant']) ? ['occupant' => ['label' => $m['occupant']['label']]] : []);
        }

        return response()->json(['tables' => $tables, 'pageSize' => RecordService::PAGE_SIZE]);
    }
}
