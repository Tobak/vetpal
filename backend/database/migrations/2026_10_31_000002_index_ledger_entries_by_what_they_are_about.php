<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App\Repositories\AccountingRepository::entryFor looks an entry up by what it
 * is about — WHERE user_id = ? AND record_id = ? (or appointment_id, or
 * batch_id) — and that runs on **every** save of a charge, a payment or a
 * batch, since the rollup has to find the entry to write.
 *
 * None of the indexes already there answers it: the range index leads on
 * entry_date, and the foreign keys lead on their own copy of the user
 * ({column}_user_id), which is a different column. So each of those saves was
 * scanning the clinic's entries. One index per link, leading on the clinic.
 */
return new class extends Migration
{
    private const LINKS = ['record_id', 'appointment_id', 'batch_id'];

    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $t) {
            foreach (self::LINKS as $column) {
                $t->index(['user_id', $column], "ledger_entries_user_id_{$column}_index");
            }
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $t) {
            foreach (self::LINKS as $column) {
                $t->dropIndex("ledger_entries_user_id_{$column}_index");
            }
        });
    }
};
