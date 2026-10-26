<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

/**
 * Reads a table exported by other software: CSV (separator and encoding
 * detected — UTF-8, or the Greek Windows-1253 of older programs) or Excel
 * (the first sheet; dates as Y-m-d). The first non-empty row is the header.
 */
final class ImportFile
{
    public const MAX_ROWS = 20000;

    /** The code of the exception for a file with column titles but no rows (an empty list, exported). */
    public const NO_ROWS = 1;

    /**
     * @return array{columns: string[], rows: array<int, string[]>}
     *
     * @throws RuntimeException unreadable, empty (code NO_ROWS) or too large
     */
    public static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $table = in_array($ext, ['xlsx', 'xls', 'ods'], true) ? self::spreadsheet($path, $ext) : self::csv((string) file_get_contents($path));
        $table = array_values(array_filter($table, fn (array $r) => implode('', array_map('trim', $r)) !== ''));
        if (count($table) < 2) {
            throw new RuntimeException(__('The file has no rows under its header.'), self::NO_ROWS);
        }
        if (count($table) - 1 > self::MAX_ROWS) {
            throw new RuntimeException(__('The file has more than :max rows: split it into smaller files.', ['max' => self::MAX_ROWS]));
        }
        // Column names: trimmed, unique ("Phone", "Phone (2)"…), never empty.
        $columns = [];
        foreach (array_shift($table) as $i => $c) {
            $c = trim((string) $c) ?: __('Column :n', ['n' => $i + 1]);
            $base = $c;
            for ($n = 2; in_array($c, $columns, true); $n++) {
                $c = "$base ($n)";
            }
            $columns[] = $c;
        }
        $rows = array_map(fn (array $r) => array_map(fn ($v) => trim((string) $v), array_pad(array_slice($r, 0, count($columns)), count($columns), '')), $table);

        return ['columns' => $columns, 'rows' => $rows];
    }

    /** @return array<int, string[]> */
    private static function csv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) iconv('CP1253', 'UTF-8//IGNORE', $text); // older Greek programs (Windows-1253)
        }
        $first = strtok($text, "\r\n") ?: '';
        $counts = [];
        foreach ([',', ';', "\t", '|'] as $d) {
            $counts[$d] = substr_count($first, $d);
        }
        arsort($counts);
        $delimiter = (string) array_key_first($counts);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $rows[] = array_map(fn ($v) => (string) $v, $row);
        }
        fclose($stream);

        return $rows;
    }

    /** @return array<int, string[]> */
    private static function spreadsheet(string $path, string $ext): array
    {
        try {
            $reader = IOFactory::createReader(ucfirst($ext)); // as its name says: a broken .xlsx is not read as text
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable) {
            throw new RuntimeException(__('The file could not be read as a spreadsheet.'));
        }
        $rows = [];
        foreach ($sheet->getRowIterator() as $row) {
            $cells = [];
            foreach ($row->getCellIterator() as $cell) {
                $value = $cell->getValue();
                if (is_numeric($value) && ExcelDate::isDateTime($cell)) {
                    $date = ExcelDate::excelToDateTimeObject((float) $value);
                    $value = $date->format(fmod((float) $value, 1.0) > 0 ? 'Y-m-d H:i' : 'Y-m-d');
                } elseif (is_float($value) && floor($value) === $value) {
                    $value = sprintf('%.0f', $value); // phones, chips: no "6.97E+9"
                }
                $cells[] = (string) ($value ?? '');
            }
            $rows[] = $cells;
        }

        return $rows;
    }
}
