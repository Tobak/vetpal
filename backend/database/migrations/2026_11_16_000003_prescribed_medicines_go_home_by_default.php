<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Add to the medications» starts ticked. A prescription is written when a
 * prescription-only medicine is **supplied** rather than given by the vet on
 * the spot (Reg. (EU) 2019/6 art. 34), so the animal takes it at home by
 * definition and the line that is the exception is one click away — where
 * before every line was the exception and the two lists drifted apart.
 *
 * The column's default and the Registry's are the same answer to the same
 * question, and a row written without the key takes this one (the card always
 * sends it; App\Services\RecordService::normalize only fills a key it was
 * given). Nothing stored changes: a line already saved keeps what it said.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescription_items', function (Blueprint $t) {
            $t->enum('add_to_medications', ['no', 'yes'])->default('yes')->change();
        });
    }

    public function down(): void
    {
        Schema::table('prescription_items', function (Blueprint $t) {
            $t->enum('add_to_medications', ['no', 'yes'])->default('no')->change();
        });
    }
};
