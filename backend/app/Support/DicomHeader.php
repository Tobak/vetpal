<?php

namespace App\Support;

/**
 * Reads the few details VetPal needs from a DICOM file's header — never its
 * pixels: which study and series it belongs to, its number, what kind of
 * imaging, body part, date, description and image size. A file is DICOM
 * when "DICM" follows its 128-byte preamble (DICOM Part 10).
 *
 * The meta group (0002) is always explicit VR little endian; the rest is
 * implicit or explicit little endian as its transfer syntax says (big
 * endian, retired since 2004, is not read). Elements are in tag order, so
 * reading stops past the last group needed (0028), before the pixel data.
 */
final class DicomHeader
{
    /** Directory records (DICOMDIR) on export CDs: DICOM, but not an image. */
    public const DIRECTORY_SOP_CLASS = '1.2.840.10008.1.3.10';

    private const IMPLICIT_LE = '1.2.840.10008.1.2';

    private const BIG_ENDIAN = '1.2.840.10008.1.2.2';

    /** Tag (group << 16 | element) => key. */
    private const TAGS = [
        0x00020002 => 'sop_class', 0x00020010 => 'transfer_syntax',
        0x00080020 => 'study_date', 0x00080060 => 'modality', 0x00081030 => 'study_description',
        0x0008103E => 'series_description', 0x00180015 => 'body_part',
        0x0020000D => 'study_uid', 0x0020000E => 'series_uid', 0x00200013 => 'instance_number',
        0x00280008 => 'frames', 0x00280010 => 'rows', 0x00280011 => 'columns',
    ];

    /** Explicit VRs whose length is 4 bytes after 2 reserved ones. */
    private const LONG_VRS = ['OB', 'OD', 'OF', 'OL', 'OV', 'OW', 'SQ', 'SV', 'UC', 'UN', 'UR', 'UT', 'UV'];

    /** Header bytes read at most (the pixel data after them is never needed). */
    private const MAX_HEADER = 4 * 1024 * 1024;

    public static function isDicom(string $bytes): bool
    {
        return strlen($bytes) >= 132 && substr($bytes, 128, 4) === 'DICM';
    }

    /**
     * The details of a DICOM file; null when it isn't one or can't be read.
     *
     * @return array<string, string|int>|null
     */
    public static function read(string $path): ?array
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return null;
        }
        $bytes = (string) fread($handle, self::MAX_HEADER);
        fclose($handle);

        return self::parse($bytes);
    }

    /** @return array<string, string|int>|null */
    public static function parse(string $bytes): ?array
    {
        if (! self::isDicom($bytes)) {
            return null;
        }
        $out = [];
        $pos = 132;
        $end = strlen($bytes);
        $explicit = true;
        $metaDone = false;
        while ($pos + 8 <= $end) {
            $group = unpack('v', $bytes, $pos)[1];
            if (! $metaDone && $group !== 0x0002) {
                // The meta group is over: the rest follows the transfer syntax.
                $metaDone = true;
                $syntax = (string) ($out['transfer_syntax'] ?? '');
                if ($syntax === self::BIG_ENDIAN) {
                    break;
                }
                $explicit = $syntax !== self::IMPLICIT_LE;
            }
            if ($group > 0x0028) {
                break; // past the last details needed (and before the pixel data, group 7FE0)
            }
            $tag = ($group << 16) | unpack('v', $bytes, $pos + 2)[1];
            [$vr, $length, $pos] = self::element($bytes, $pos + 4, $explicit);
            if ($vr === null) {
                break;
            }
            if ($length === 0xFFFFFFFF) {
                // A sequence (or item) of undefined length: skip to its delimiter.
                $pos = self::skipSequence($bytes, $pos, $end, $explicit);
                if ($pos === null) {
                    break;
                }

                continue;
            }
            if ($pos + $length > $end) {
                break;
            }
            if (isset(self::TAGS[$tag]) && ($value = self::value(substr($bytes, $pos, $length), $vr, $tag)) !== '') {
                $out[self::TAGS[$tag]] = $value; // an empty value counts as not given
            }
            $pos += $length;
        }
        foreach (['instance_number', 'frames'] as $key) {
            if (isset($out[$key])) {
                $out[$key] = (int) $out[$key];
            }
        }

        return $out;
    }

    /**
     * The VR ('' for implicit) and length of the element whose VR/length
     * start at $pos, and where its value starts.
     *
     * @return array{0: ?string, 1: int, 2: int}
     */
    private static function element(string $bytes, int $pos, bool $explicit): array
    {
        if (! $explicit) {
            return strlen($bytes) >= $pos + 4 ? ['', unpack('V', $bytes, $pos)[1], $pos + 4] : [null, 0, $pos];
        }
        if (strlen($bytes) < $pos + 4) {
            return [null, 0, $pos];
        }
        $vr = substr($bytes, $pos, 2);
        if (! preg_match('/^[A-Z]{2}$/', $vr)) {
            return [null, 0, $pos];
        }
        if (in_array($vr, self::LONG_VRS, true)) {
            return strlen($bytes) >= $pos + 8 ? [$vr, unpack('V', $bytes, $pos + 4)[1], $pos + 8] : [null, 0, $pos];
        }

        return [$vr, unpack('v', $bytes, $pos + 2)[1], $pos + 4];
    }

    /**
     * Past a sequence of undefined length (its items, nested sequences and
     * all), from its first item to after its delimiter (FFFE,E0DD).
     */
    private static function skipSequence(string $bytes, int $pos, int $end, bool $explicit, int $depth = 0): ?int
    {
        if ($depth > 16) {
            return null; // nested deeper than any real file: not readable
        }
        while ($pos + 8 <= $end) {
            [$group, $element] = [unpack('v', $bytes, $pos)[1], unpack('v', $bytes, $pos + 2)[1]];
            $length = unpack('V', $bytes, $pos + 4)[1];
            $pos += 8;
            if ($group !== 0xFFFE) {
                return null;
            }
            if ($element === 0xE0DD) {
                return $pos; // end of the sequence
            }
            if ($length !== 0xFFFFFFFF) {
                $pos += $length; // an item of known length

                continue;
            }
            // An item of undefined length: its elements up to the item delimiter (FFFE,E00D).
            while (true) {
                if ($pos + 8 > $end) {
                    return null;
                }
                if (unpack('v', $bytes, $pos)[1] === 0xFFFE && unpack('v', $bytes, $pos + 2)[1] === 0xE00D) {
                    $pos += 8;
                    break;
                }
                [$vr, $length, $pos] = self::element($bytes, $pos + 4, $explicit);
                if ($vr === null) {
                    return null;
                }
                $pos = $length === 0xFFFFFFFF ? self::skipSequence($bytes, $pos, $end, $explicit, $depth + 1) : $pos + $length;
                if ($pos === null) {
                    return null;
                }
            }
        }

        return null;
    }

    private static function value(string $raw, string $vr, int $tag): string|int
    {
        if ($vr === 'US' || ($vr === '' && in_array($tag, [0x00280010, 0x00280011], true))) {
            return strlen($raw) >= 2 ? unpack('v', $raw)[1] : 0;
        }
        // Text: trailing spaces and the NUL padding of UIDs go; only printable characters stay.
        $text = trim(rtrim($raw, "\0 "));

        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_convert_encoding($text, 'UTF-8', 'UTF-8, ISO-8859-1')), 0, 150);
    }
}
