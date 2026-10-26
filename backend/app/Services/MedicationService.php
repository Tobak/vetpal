<?php

namespace App\Services;

use App\Support\Registry;

/** Rules for a patient's medications (the table validator of 'medications'). */
class MedicationService
{
    /** It can't end before it starts (ending the day it starts is a one-day course). */
    public function rowErrors(array $data): array
    {
        [$start, $end] = [$data['start_date'] ?? null, $data['end_date'] ?? null];
        if ($start !== null && $end !== null && $end < $start) { // Y-m-d: compares as strings
            $label = fn (string $f) => Registry::fieldLabel('medications', $f);

            return [__('«:field» can\'t be before «:other»', ['field' => $label('end_date'), 'other' => mb_strtolower($label('start_date'))])];
        }

        return [];
    }
}
