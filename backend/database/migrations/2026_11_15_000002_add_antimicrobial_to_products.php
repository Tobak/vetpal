<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a material is an antimicrobial. It is the one thing about a medicine
 * the law reads differently: a prescription naming one is good for five days
 * and not three weeks (Reg. (EU) 2019/6 art. 105(10)), so a prescription line
 * copies this from the material it was taken off and the validity follows by
 * itself (App\Services\PrescriptionService).
 *
 * Its own column rather than another 'category': a material is a vaccine, a
 * medicine or a controlled drug — what it *is* — and being an antimicrobial
 * cuts across all three.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->enum('antimicrobial', ['no', 'yes'])->default('no')->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('antimicrobial');
        });
    }
};
