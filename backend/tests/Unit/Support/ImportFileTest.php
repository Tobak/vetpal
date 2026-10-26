<?php

namespace Tests\Unit\Support;

use App\Support\ImportFile;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

class ImportFileTest extends TestCase
{
    private function file(string $content, string $ext = 'csv'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').".$ext";
        file_put_contents($path, $content);

        return $path;
    }

    public function test_csv_separator_and_greek_windows_encoding_are_detected(): void
    {
        $text = iconv('UTF-8', 'CP1253', "Κωδικός;Ονοματεπώνυμο;Κινητό\nK1;Μαρία Παπαδοπούλου;6900000001\n\n");
        $t = ImportFile::read($this->file($text), 'clients.csv');
        $this->assertSame(['Κωδικός', 'Ονοματεπώνυμο', 'Κινητό'], $t['columns']);
        $this->assertSame([['K1', 'Μαρία Παπαδοπούλου', '6900000001']], $t['rows']); // the empty line is dropped

        $t = ImportFile::read($this->file("\xEF\xBB\xBFName\tPhone\tPhone\n\"Smith, Jo\"\t1\n"), 'x.csv');
        $this->assertSame(['Name', 'Phone', 'Phone (2)'], $t['columns']); // duplicate names made unique
        $this->assertSame([['Smith, Jo', '1', '']], $t['rows']);           // short rows padded
    }

    public function test_excel_dates_and_long_numbers_come_out_as_text(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['Pet', 'Born', 'Chip'], ['Λούνα', ExcelDate::PHPToExcel(new \DateTime('2021-04-12')), 941000012345678]]);
        $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($book))->save($path);

        $t = ImportFile::read($path, 'pets.xlsx');
        $this->assertSame([['Λούνα', '2021-04-12', '941000012345678']], $t['rows']);
    }

    public function test_empty_or_unreadable_files_are_refused(): void
    {
        $this->expectException(RuntimeException::class);
        ImportFile::read($this->file("only,a,header\n"), 'x.csv');
    }

    public function test_a_broken_spreadsheet_is_refused(): void
    {
        $this->expectExceptionMessage('The file could not be read as a spreadsheet.');
        ImportFile::read($this->file('not a zip', 'xlsx'), 'x.xlsx');
    }
}
