<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The oxygen saturation of a check, beside the pulse it is read with [239]:
 * SpO₂, the percentage of haemoglobin carrying oxygen as a pulse oximeter
 * estimates it from the toe, the ear, the lip or the tongue.
 *
 * It belongs with the three vitals the sheet already keeps and not on the
 * line's own card with the urine and the faeces: it is taken by the same
 * device and in the same breath as the pulse — the probe is already on the
 * animal — and it is the figure that says an animal needs oxygen *now*, which
 * is the one thing a ward's sheet is read for between rounds. A clinic without
 * an oximeter leaves it empty, as it leaves the temperature empty.
 *
 * `unsignedTinyInteger` is the column a percentage asks for (0–255 holds
 * 0–100 with room to spare, in one byte), and the Registry's `min`/`max` are
 * what refuse 101 — not a CHECK constraint, which this schema has nowhere
 * (MySQL 8 as well as MariaDB).
 *
 * The table is named literally for Larastan, as in every migration here
 * (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hospital_entries', function (Blueprint $t) {
            $t->unsignedTinyInteger('spo2_pct')->nullable()->after('respiration_bpm');
        });
    }

    public function down(): void
    {
        Schema::table('hospital_entries', function (Blueprint $t) {
            $t->dropColumn('spo2_pct');
        });
    }
};
