<?php

namespace App\Services;

use App\Repositories\RecordRepository;
use App\Support\VatNumber;

/** Sample ΑΦΜ for owners who have none (demo and test data). */
class VatNumberService
{
    public function __construct(private RecordRepository $records) {}

    /**
     * Give every owner without a VAT number a valid, unique one; existing
     * numbers are kept. Each owner's number is derived from their ID, so
     * a fresh run gives the same numbers. Returns how many were filled.
     */
    public function fillMissing(): int
    {
        $owners = $this->records->columnsById('owners', ['vat_number']);
        $taken = array_fill_keys(array_filter(array_column($owners, 'vat_number')), true);
        $missing = array_keys(array_filter($owners, fn (array $o) => ($o['vat_number'] ?? null) === null));
        sort($missing);

        return $this->records->transaction(function () use ($missing, &$taken) {
            foreach ($missing as $id) {
                // Personal ΑΦΜ start with 1: 1 + seven digits from the ID, + the check digit.
                $base = 10_000_000 + crc32((string) $id) % 10_000_000;
                while (isset($taken[$vat = VatNumber::complete($base)])) {
                    $base = $base === 19_999_999 ? 10_000_000 : $base + 1;
                }
                $taken[$vat] = true;
                $this->records->update('owners', (string) $id, ['vat_number' => $vat]);
            }

            return count($missing);
        });
    }
}
