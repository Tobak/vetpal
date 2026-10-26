<?php

namespace Tests\Concerns;

/**
 * Small but valid DICOM files (Part 10) for tests: a preamble, "DICM", the
 * meta group, then a 16-bit grey X-ray image, in explicit or implicit VR
 * little endian, with a nested sequence of undefined length before the
 * details read (so parsers must skip it properly).
 */
trait MakesDicom
{
    /** $pixels: 16-bit little-endian samples (rows × columns); a ramp if not given. */
    protected function dicom(array $values = [], bool $explicit = true, int $rows = 4, int $columns = 4, ?string $pixels = null): string
    {
        $v = $values + [
            'sop_class' => '1.2.840.10008.5.1.4.1.1.1.1', // Digital X-Ray Image Storage
            'study_date' => '20261020', 'modality' => 'DX', 'study_description' => 'Θώρακας',
            'body_part' => 'THORAX', 'study_uid' => '1.2.826.0.1.3680043.2.1125.1', 'series_uid' => '1.2.826.0.1.3680043.2.1125.1.1',
            'instance_number' => '1', 'patient_name' => 'Λούνα^Παπαδοπούλου',
        ];
        $syntax = $explicit ? '1.2.840.10008.1.2.1' : '1.2.840.10008.1.2';
        $meta = $this->element(0x0002, 0x0001, 'OB', "\x00\x01", true)
            .$this->element(0x0002, 0x0002, 'UI', $v['sop_class'], true)
            .$this->element(0x0002, 0x0003, 'UI', '1.2.3.4.5.6', true)
            .$this->element(0x0002, 0x0010, 'UI', $syntax, true);
        $meta = $this->element(0x0002, 0x0000, 'UL', pack('V', strlen($meta)), true).$meta;

        $item = $this->element(0x0008, 0x1150, 'UI', '1.2.840.10008.5.1.4.1.1.1', $explicit)
            .$this->element(0x0008, 0x1155, 'UI', '9.8.7', $explicit);
        // (0008,1140) a sequence of undefined length with one item of undefined length.
        $sequence = pack('vv', 0x0008, 0x1140).($explicit ? "SQ\0\0" : '').pack('V', 0xFFFFFFFF)
            .pack('vvV', 0xFFFE, 0xE000, 0xFFFFFFFF).$item.pack('vvV', 0xFFFE, 0xE00D, 0)
            .pack('vvV', 0xFFFE, 0xE0DD, 0);
        if ($pixels === null) {
            $pixels = '';
            for ($i = 0; $i < $rows * $columns; $i++) {
                $pixels .= pack('v', (int) round($i * 4095 / max(1, $rows * $columns - 1))); // a ramp, 12 bits stored
            }
        }
        $set = $this->element(0x0008, 0x0016, 'UI', $v['sop_class'], $explicit)
            .$this->element(0x0008, 0x0020, 'DA', $v['study_date'], $explicit)
            .$this->element(0x0008, 0x0060, 'CS', $v['modality'], $explicit)
            .$this->element(0x0008, 0x1030, 'LO', $v['study_description'], $explicit)
            .$sequence
            .$this->element(0x0010, 0x0010, 'PN', $v['patient_name'], $explicit)
            .$this->element(0x0018, 0x0015, 'CS', $v['body_part'], $explicit)
            .$this->element(0x0020, 0x000D, 'UI', $v['study_uid'], $explicit)
            .$this->element(0x0020, 0x000E, 'UI', $v['series_uid'], $explicit)
            .$this->element(0x0020, 0x0013, 'IS', $v['instance_number'], $explicit)
            .$this->element(0x0028, 0x0002, 'US', pack('v', 1), $explicit)
            .$this->element(0x0028, 0x0004, 'CS', 'MONOCHROME2', $explicit)
            .$this->element(0x0028, 0x0010, 'US', pack('v', $rows), $explicit)
            .$this->element(0x0028, 0x0011, 'US', pack('v', $columns), $explicit)
            .$this->element(0x0028, 0x0030, 'DS', '0.2\\0.2', $explicit)
            .$this->element(0x0028, 0x0100, 'US', pack('v', 16), $explicit)
            .$this->element(0x0028, 0x0101, 'US', pack('v', 12), $explicit)
            .$this->element(0x0028, 0x0102, 'US', pack('v', 11), $explicit)
            .$this->element(0x0028, 0x0103, 'US', pack('v', 0), $explicit)
            .$this->element(0x0028, 0x1050, 'DS', '2048', $explicit)
            .$this->element(0x0028, 0x1051, 'DS', '4096', $explicit)
            .$this->element(0x7FE0, 0x0010, 'OW', $pixels, $explicit);

        return str_repeat("\0", 128).'DICM'.$meta.$set;
    }

    /** One element; values padded to even length (UIDs with NUL, text with a space). */
    private function element(int $group, int $element, string $vr, string $value, bool $explicit): string
    {
        if (strlen($value) % 2) {
            $value .= $vr === 'UI' ? "\0" : ' ';
        }
        $head = pack('vv', $group, $element);
        if (! $explicit) {
            return $head.pack('V', strlen($value)).$value;
        }
        if (in_array($vr, ['OB', 'OW', 'SQ', 'UN', 'UT'], true)) {
            return $head.$vr."\0\0".pack('V', strlen($value)).$value;
        }

        return $head.$vr.pack('v', strlen($value)).$value;
    }
}
