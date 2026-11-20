<?php

namespace App\Support;

/**
 * What a pack's barcode says, read the GS1 way: the 2D code on a medicine or
 * vaccine pack (GS1 DataMatrix — product, lot, expiry, serial), or the plain
 * linear barcode on anything else (an EAN-13 or another GTIN, the product alone).
 *
 * A code arrives in one of three shapes, and all three are read:
 *   - from a camera, with the FNC1 separator as a GS character (ASCII 29) after
 *     every field of variable length — unambiguous;
 *   - from a keyboard-mode scanner, which often loses that separator, the GS
 *     being a control key a browser box never receives — so a field of variable
 *     length (a lot, a serial) has to be told from the next field by trying
 *     where it could end, the shortest first, keeping the first split that reads
 *     to the end with no field twice and every fixed field valid (a GTIN's check
 *     digit, a date's month);
 *   - as printed under the code, with the field numbers in brackets:
 *     «(01)05012345678900(17)270131(10)AB12».
 *
 * Only the fields a pack carries are known: anything else is not a pack's code
 * and reads as nothing (null), never half.
 */
final class Gs1
{
    public const GS = "\x1D";

    /** Fields of fixed length: GTIN, the contained GTIN, and the dates. */
    private const FIXED = ['01' => 14, '02' => 14, '11' => 6, '13' => 6, '15' => 6, '16' => 6, '17' => 6];

    /** Fields of variable length, with their longest: lot, serial, variant, count, national numbers. */
    private const VARIABLE = ['10' => 20, '21' => 20, '22' => 20, '30' => 8, '240' => 30, '241' => 30,
        '710' => 20, '711' => 20, '712' => 20, '713' => 20, '714' => 20, '715' => 20];

    /** Longer than any pack's code: beyond it the input is not one, and the search below stays small. */
    private const MAX_LENGTH = 150;

    /**
     * The pack the code describes: its GTIN (always 14 digits), and the lot,
     * the expiry date (Y-m-d) and the serial where the code carries them.
     *
     * @return array{gtin: string, lot: ?string, expiry: ?string, serial: ?string}|null
     */
    public static function parse(string $code): ?array
    {
        // A scanner may prefix the symbology (]d2 DataMatrix, ]C1 GS1-128, ]Q3 QR, ]e0 DataBar).
        $code = preg_replace('/^\][A-Za-z]\d/', '', trim($code)) ?? '';
        if ($code === '' || strlen($code) > self::MAX_LENGTH) {
            return null;
        }
        if (self::validGtin($code)) {
            return ['gtin' => self::gtin14($code), 'lot' => null, 'expiry' => null, 'serial' => null];
        }
        $fields = str_starts_with($code, '(') ? self::bracketed($code) : self::read(ltrim($code, self::GS), []);
        if ($fields === null || ! isset($fields['01'])) {
            return null;
        }

        return ['gtin' => $fields['01'], 'lot' => $fields['10'] ?? null,
            'expiry' => isset($fields['17']) ? self::date($fields['17']) : null, 'serial' => $fields['21'] ?? null];
    }

    /** A GTIN-8, -12, -13 or -14 with its check digit right. */
    public static function validGtin(string $digits): bool
    {
        if (! preg_match('/^(\d{8}|\d{12,14})$/', $digits)) {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev(substr($digits, 0, -1))) as $i => $d) {
            $sum += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($digits, -1);
    }

    /** The 14-digit form every GTIN is padded to. */
    public static function gtin14(string $gtin): string
    {
        return str_pad($gtin, 14, '0', STR_PAD_LEFT);
    }

    /**
     * Every form a GTIN may have been typed in: the 14 digits, and the 13, 12
     * or 8 left when its leading zeros are dropped — an EAN-13 typed off the
     * box is the same product as the 14 digits a DataMatrix carries.
     *
     * @return list<string>
     */
    public static function forms(string $gtin): array
    {
        $gtin = self::gtin14($gtin);
        $forms = [$gtin];
        foreach ([13, 12, 8] as $length) {
            if (strspn($gtin, '0') >= 14 - $length) {
                $forms[] = substr($gtin, 14 - $length);
            }
        }

        return $forms;
    }

    /**
     * Fields read from where $s starts to its end, or null where no split reads.
     *
     * @param  array<int|string, true>  $seen  keyed by field number, PHP making «10» the integer 10
     * @return array<int|string, string>|null  keyed the same way
     */
    private static function read(string $s, array $seen): ?array
    {
        if ($s === '') {
            return [];
        }
        foreach ([2, 3] as $n) {
            $ai = substr($s, 0, $n);
            if (isset($seen[$ai])) {
                continue;
            }
            $body = substr($s, $n);
            if (isset(self::FIXED[$ai])) {
                $value = substr($body, 0, self::FIXED[$ai]);
                if (self::fixedValid($ai, $value)) {
                    $rest = self::read(ltrim(substr($body, self::FIXED[$ai]), self::GS), $seen + [$ai => true]);
                    if ($rest !== null) {
                        return [$ai => $value] + $rest;
                    }
                }
            } elseif (isset(self::VARIABLE[$ai])) {
                $gs = strpos($body, self::GS);
                // With a separator the field ends there; without one, wherever the rest reads.
                $lengths = $gs !== false ? [$gs] : range(1, min(self::VARIABLE[$ai], strlen($body)));
                foreach ($lengths as $length) {
                    $value = substr($body, 0, $length);
                    if ($length < 1 || $length > self::VARIABLE[$ai] || ! preg_match('/^[\x21-\x7E]+$/', $value)) {
                        continue;
                    }
                    $rest = self::read(ltrim(substr($body, $length), self::GS), $seen + [$ai => true]);
                    if ($rest !== null) {
                        return [$ai => $value] + $rest;
                    }
                }
            }
        }

        return null;
    }

    /**
     * «(01)…(17)…(10)…» — the fields named, so nothing to guess.
     *
     * @return array<int|string, string>|null
     */
    private static function bracketed(string $code): ?array
    {
        if (! preg_match('/^(\(\d{2,3}\)[^()]+)+$/', $code)) {
            return null;
        }
        preg_match_all('/\((\d{2,3})\)([^()]+)/', $code, $m, PREG_SET_ORDER);
        $fields = [];
        foreach ($m as [, $ai, $value]) {
            $value = trim($value);
            $fixed = self::FIXED[$ai] ?? null;
            if (isset($fields[$ai]) || ($fixed !== null ? ! self::fixedValid($ai, $value) || strlen($value) !== $fixed
                : ! isset(self::VARIABLE[$ai]) || strlen($value) > self::VARIABLE[$ai])) {
                return null;
            }
            $fields[$ai] = $value;
        }

        return $fields;
    }

    private static function fixedValid(string $ai, string $value): bool
    {
        if (strlen($value) !== self::FIXED[$ai]) {
            return false;
        }

        return in_array($ai, ['01', '02'], true) ? self::validGtin($value) : self::date($value) !== null;
    }

    /** YYMMDD as Y-m-d; a day of 00 is the month's last, as GS1 has it for an expiry. */
    private static function date(string $yymmdd): ?string
    {
        if (! preg_match('/^(\d\d)(\d\d)(\d\d)$/', $yymmdd, $m) || $m[2] < 1 || $m[2] > 12) {
            return null;
        }
        [$y, $mo, $d] = [2000 + (int) $m[1], (int) $m[2], (int) $m[3]];
        $last = (int) date('t', (int) mktime(0, 0, 0, $mo, 1, $y));
        if ($d > $last) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d === 0 ? $last : $d);
    }
}
