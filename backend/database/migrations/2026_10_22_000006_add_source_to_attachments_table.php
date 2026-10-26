<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a file came from when it isn't the clinic's own: credit and link (photos from Wikimedia Commons). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->string('source', 255)->nullable()->after('sha256');      // "Author · CC BY-SA 4.0 · Wikimedia Commons"
            $table->string('source_url', 500)->nullable()->after('source');  // the file's page there
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropColumn(['source', 'source_url']);
        });
    }
};
