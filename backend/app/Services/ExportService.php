<?php

namespace App\Services;

use App\Repositories\RecordRepository;
use App\Support\ImportFile;
use App\Support\Registry;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/**
 * Everything that can be imported, exported at once: a zip with one Excel
 * file per list (owners, patients, vets, appointments, visits, medications),
 * numbered in the order they import. The files have the import templates'
 * column titles, so the zip's files import back by themselves — into this
 * VetPal (nothing changes) or into a new one (codes kept).
 *
 * Linked records are given by code, which import uses first, and by name
 * beside it for people to read; species and breeds (not exported: every
 * VetPal has them) by name first. Choices are written as their label,
 * dates as YYYY-MM-DD, times as YYYY-MM-DD HH:MM.
 */
class ExportService
{
    public function __construct(
        private ImportService $import,
        private RecordRepository $records,
    ) {}

    /**
     * Write the zip to a temporary file.
     *
     * @return array{name: string, path: string}
     */
    public function zip(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vetpal-export');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the export file.');
        }
        $parts = [];
        foreach (ImportService::TABLES as $n => $table) {
            // A list longer than an import file may be is split into several files.
            $chunks = array_chunk($this->records->allRows($table), ImportFile::MAX_ROWS) ?: [[]];
            foreach ($chunks as $i => $rows) {
                $file = tempnam(sys_get_temp_dir(), 'vetpal-sheet');
                (new Xlsx($this->book($table, $rows)))->save($file);
                $parts[] = $file;
                $suffix = count($chunks) > 1 ? ' ('.($i + 1).')' : '';
                $zip->addFile($file, ($n + 1).' - '.self::safe(Registry::tableLabel($table)).$suffix.'.xlsx');
            }
        }
        $zip->close();
        array_map('unlink', $parts);

        return ['name' => 'VetPal - '.__('Export').' '.date('Y-m-d').'.zip', 'path' => $path];
    }

    /** One list's rows under the template's titles, linked records by code first (by name for species and breeds). */
    private function book(string $table, array $rows): Spreadsheet
    {
        $fields = Registry::TABLES[$table]['fields'];
        $targets = [];
        foreach ($this->import->targets($table) as $t) {
            $targets[explode(':', $t['key'])[0]][] = $t;
        }
        $ordered = [];
        foreach ($targets as $field => $group) {
            $f = $fields[$field];
            if ($f['type'] === 'fk' && in_array($f['ref'], ImportService::TABLES, true)) {
                usort($group, fn ($a, $b) => (str_contains($a['key'], ':') <=> str_contains($b['key'], ':')));
            }
            array_push($ordered, ...$group);
        }
        [$book, $keys] = $this->import->sheet($table, $ordered);
        $sheet = $book->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($keys as $col => $key) {
                $value = $this->value($table, $key, $row);
                if ($value === null || $value === '') {
                    continue;
                }
                $type = $fields[explode(':', $key)[0]]['type'];
                $cell = $sheet->getCell([$col, $r + 2]);
                if (in_array($type, ['integer', 'decimal'], true) && ! str_contains($key, ':')) {
                    $cell->setValueExplicit((float) $value, DataType::TYPE_NUMERIC);
                    if ($type === 'decimal') {
                        $cell->getStyle()->getNumberFormat()->setFormatCode('0.'.str_repeat('0', $fields[$key]['decimals'] ?? 2));
                    }
                } else {
                    // As text: phone numbers and ΑΦΜ keep their leading zeros, dates stay as written.
                    $cell->setValueExplicit($value, DataType::TYPE_STRING);
                }
            }
        }

        return $book;
    }

    /** A cell as written: a choice's label, a linked record's name (or its owner's), a time without seconds. */
    private function value(string $table, string $key, array $row): ?string
    {
        [$field, $how] = array_pad(explode(':', $key), 2, null);
        $f = Registry::TABLES[$table]['fields'][$field];
        $v = $row[$field] ?? null;
        if ($v === null) {
            return null;
        }
        if ($how !== null) {
            $ref = Registry::TABLES[$f['ref']];
            $linked = $this->linked($f['ref'])[$v] ?? null;
            if ($how === 'with') {
                $parent = $linked[$ref['option_with']] ?? null;
                $parentTable = Registry::TABLES[$f['ref']]['fields'][$ref['option_with']]['ref'];

                return $parent === null ? null : $this->display($parentTable, $this->linked($parentTable)[$parent][Registry::TABLES[$parentTable]['display']] ?? null);
            }

            return $this->display($f['ref'], $linked[$ref['display']] ?? null);
        }

        return match ($f['type']) {
            'enum' => Registry::enumLabel($f, (string) $v),
            'datetime' => substr((string) $v, 0, 16),
            default => (string) $v,
        };
    }

    /** A record's display value as written in the file (an appointment's time without seconds). */
    private function display(string $table, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $type = Registry::TABLES[$table]['fields'][Registry::TABLES[$table]['display']]['type'];

        return $type === 'datetime' ? substr((string) $value, 0, 16) : (string) $value;
    }

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $linked = [];

    /** Display and parent columns of every record of $table, by ID. */
    private function linked(string $table): array
    {
        $m = Registry::tables()[$table];

        return $this->linked[$table] ??= $this->records->columnsById($table, array_values(array_filter([$m['display'], $m['option_with'] ?? null])));
    }

    /** A file name without the characters Windows refuses. */
    private static function safe(string $name): string
    {
        return trim(str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], ' ', $name));
    }
}
