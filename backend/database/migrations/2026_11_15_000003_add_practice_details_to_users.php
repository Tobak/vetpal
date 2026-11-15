<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the practice is called in writing: where it is, how it is reached and
 * its ΑΦΜ. Until now the only thing VetPal knew about a clinic itself was its
 * name (`users.name`, «your name or the clinic's»), which was enough while
 * nothing was ever printed. A prescription has to carry the prescriber's
 * contact details (Reg. (EU) 2019/6 art. 105(5)(d)), so these head the sheet
 * — and any document the app prints later.
 *
 * On the clinic's own row: they belong to the account holder, like the plan
 * and the people, and App\Models\User::clinicRow() is what reads them, so a
 * colleague invited into the clinic prints the clinic's letterhead and not
 * their own blank one.
 *
 * Written out one by one with the table named literally: Larastan reads the
 * migrations for a model's columns, and a loop over a list leaves it blind to
 * them (SKILLS §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('address', 150)->nullable()->after('notes');
            $t->string('town', 100)->nullable()->after('address');
            $t->string('postal_code', 20)->nullable()->after('town');
            $t->string('phone', 20)->nullable()->after('postal_code');
            $t->string('vat_number', 9)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['address', 'town', 'postal_code', 'phone', 'vat_number']);
        });
    }
};
