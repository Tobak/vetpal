<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Column matchings remembered for imports from other software: a file with
 * the same columns (its "signature") gets the same matching suggested again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);                  // e.g. "VetSoft — πελάτες"
            $t->string('table_name', 50);             // the VetPal table it fills
            $t->char('signature', 40);                // sha1 of the file's column names
            $t->json('mapping');                      // file column => VetPal target ("owner_id:name"…)
            $t->timestamps();
            $t->unique(['signature', 'table_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_mappings');
    }
};
