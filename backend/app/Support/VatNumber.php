<?php

namespace App\Support;

/**
 * Greek VAT numbers (ΑΦΜ): 9 digits, the last a check digit — the first
 * eight weighted by 2⁸…2¹, summed, mod 11, mod 10.
 */
final class VatNumber
{
    /** The check digit for the first eight digits. */
    public static function checkDigit(string $first8): int
    {
        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $first8[$i] << (8 - $i);
        }

        return $sum % 11 % 10;
    }

    /** 9 digits, not all zeros, with the right check digit. */
    public static function isValid(string $digits): bool
    {
        return preg_match('/^\d{9}$/', $digits) === 1 && $digits !== '000000000'
            && self::checkDigit($digits) === (int) $digits[8];
    }

    /** A valid ΑΦΜ from eight digits (0–99 999 999), check digit appended. */
    public static function complete(int $first8): string
    {
        $base = sprintf('%08d', $first8);

        return $base.self::checkDigit($base);
    }
}
