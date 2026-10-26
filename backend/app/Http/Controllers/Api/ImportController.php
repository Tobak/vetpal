<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\ExportService;
use App\Services\ImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Import from other software (see App\Services\ImportService):
 *   POST /import/analyze  (multipart: file)                      read it, suggest a matching
 *   POST /import/analyze-zip (multipart: file)                   the same for each CSV / Excel file in a zip
 *   POST /import/run      {token, table, mapping, remember_as?}  import with the chosen matching
 *   GET  /import/template/{table}?lang=el[&example=1]             an empty Excel file to fill in (or filled with examples)
 *   GET  /export?lang=el                                          everything importable, one Excel file per list, in a zip
 */
class ImportController extends Controller
{
    public function analyze(Request $request, ImportService $import): JsonResponse
    {
        return response()->json($import->analyze($request->file('file')));
    }

    public function analyzeZip(Request $request, ImportService $import): JsonResponse
    {
        return response()->json($import->analyzeZip($request->file('file')));
    }

    /** A download link sends no X-Locale header: the language comes as ?lang. */
    public function template(Request $request, string $table, ImportService $import): StreamedResponse
    {
        $this->useLanguageOf($request);
        ['name' => $name, 'spreadsheet' => $book] = $import->template($table, $request->boolean('example'));

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function export(Request $request, ExportService $export): BinaryFileResponse
    {
        $this->useLanguageOf($request);
        ['name' => $name, 'path' => $path] = $export->zip();

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function useLanguageOf(Request $request): void
    {
        if (in_array($lang = $request->query('lang'), SetLocale::LOCALES, true)) {
            app()->setLocale($lang);
        }
    }

    public function run(Request $request, ImportService $import): JsonResponse
    {
        $text = fn (string $key) => is_string($v = $request->input($key)) ? $v : '';
        $mapping = $request->input('mapping');

        return response()->json($import->run($text('token'), $text('table'), is_array($mapping) ? $mapping : [], $text('remember_as')));
    }
}
