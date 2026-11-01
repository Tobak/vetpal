<?php

namespace App\Services;

use App\Support\Registry;

/**
 * Rules for a billed line (the table validator of 'charges').
 *
 * A charge is on a visit or on an appointment — exactly one of the two. The
 * Registry can say a field is required, but not "one of these two", so it is
 * checked here; the validator sees the stored row merged in, so a partial
 * update cannot empty both.
 *
 * Both parents are allowed to exist because a vaccination or a nail clip often
 * never becomes a clinical history entry at all, and a clinic that cannot bill
 * such a visit stops using the books in week one.
 */
class ChargeService
{
    /** @return string[] */
    public function rowErrors(array $data): array
    {
        $on = array_filter([$data['record_id'] ?? null, $data['appointment_id'] ?? null], fn ($v) => $v !== null && $v !== '');
        if (count($on) === 1) {
            return [];
        }
        $label = fn (string $f) => Registry::fieldLabel('charges', $f);

        return [count($on) === 0
            ? __('A charge needs a :visit or an :appointment.', ['visit' => mb_strtolower($label('record_id')), 'appointment' => mb_strtolower($label('appointment_id'))])
            : __('A charge is on a :visit or an :appointment, not both.', ['visit' => mb_strtolower($label('record_id')), 'appointment' => mb_strtolower($label('appointment_id'))])];
    }
}
