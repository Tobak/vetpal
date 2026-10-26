<?php

namespace Tests\Unit\Support;

use App\Support\DicomHeader;
use Tests\Concerns\MakesDicom;
use Tests\TestCase;

class DicomHeaderTest extends TestCase
{
    use MakesDicom;

    private const EXPECTED = [
        'sop_class' => '1.2.840.10008.5.1.4.1.1.1.1', 'transfer_syntax' => '1.2.840.10008.1.2.1',
        'study_date' => '20261020', 'modality' => 'DX', 'study_description' => 'Θώρακας', 'body_part' => 'THORAX',
        'study_uid' => '1.2.826.0.1.3680043.2.1125.1', 'series_uid' => '1.2.826.0.1.3680043.2.1125.1.1',
        'instance_number' => 1, 'rows' => 4, 'columns' => 4,
    ];

    public function test_reads_the_details_past_a_nested_sequence_in_explicit_vr(): void
    {
        $this->assertSame(self::EXPECTED, DicomHeader::parse($this->dicom()));
    }

    public function test_reads_implicit_vr_too(): void
    {
        $this->assertSame(array_replace(self::EXPECTED, ['transfer_syntax' => '1.2.840.10008.1.2']), DicomHeader::parse($this->dicom(explicit: false)));
    }

    public function test_only_dicom_files_and_never_the_patient_name(): void
    {
        $this->assertNull(DicomHeader::parse('%PDF-1.4 not dicom'));
        $this->assertNull(DicomHeader::parse(str_repeat("\0", 128).'DICX'));
        $this->assertFalse(DicomHeader::isDicom('short'));
        $this->assertTrue(DicomHeader::isDicom($this->dicom()));
        $this->assertArrayNotHasKey('patient_name', DicomHeader::parse($this->dicom()));
    }

    public function test_a_truncated_or_garbled_file_gives_what_was_read_without_failing(): void
    {
        $bytes = $this->dicom();
        $cut = DicomHeader::parse(substr($bytes, 0, strpos($bytes, 'THORAX')));
        $this->assertSame('DX', $cut['modality']);
        $this->assertArrayNotHasKey('body_part', $cut);

        $garbled = substr($bytes, 0, 300).str_repeat("\xFF", 64);
        $this->assertIsArray(DicomHeader::parse($garbled));
    }

    public function test_reads_a_file_from_disk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dcm');
        file_put_contents($path, $this->dicom(['modality' => 'US']));
        $this->assertSame('US', DicomHeader::read($path)['modality']);
        unlink($path);
        $this->assertNull(DicomHeader::read($path));
    }
}
