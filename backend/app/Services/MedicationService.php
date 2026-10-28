<?php

namespace App\Services;

use App\Support\Registry;

/** Rules for a patient's medications (the table validator of 'medications'). */
class MedicationService
{
    /**
     * It must end after it starts: the day it starts is not an end, so a course
     * that stops the same day is left ongoing (no end date) instead.
     *
     * Ending *before* it starts — and starting after it ends — is caught earlier,
     * by the field's not_before (App\Services\RecordService), which names
     * whichever of the two dates was just changed. This adds the one case that
     * leaves: the two being the same day.
     */
    public function rowErrors(array $data): array
    {
        [$start, $end] = [$data['start_date'] ?? null, $data['end_date'] ?? null];
        if ($start !== null && $end !== null && $end <= $start) { // Y-m-d: compares as strings
            $label = fn (string $f) => Registry::fieldLabel('medications', $f);

            return [__('«:field» must be after «:other»', ['field' => $label('end_date'), 'other' => mb_strtolower($label('start_date'))])];
        }

        return [];
    }
}
