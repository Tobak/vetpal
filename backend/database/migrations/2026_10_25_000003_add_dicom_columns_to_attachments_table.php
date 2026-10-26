<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DICOM images (X-ray, ultrasound, CT…) uploaded as patient files: the
 * study and series each file belongs to and its place in them, read from
 * the file's header (App\Support\DicomHeader), so a study's images are
 * listed and viewed together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $t) {
            $t->string('study_uid', 64)->nullable()->after('source_url');
            $t->string('series_uid', 64)->nullable()->after('study_uid');
            $t->unsignedInteger('instance_number')->nullable()->after('series_uid');
            $t->string('modality', 16)->nullable()->after('instance_number');   // DX, CR, US, CT…
            $t->string('body_part', 64)->nullable()->after('modality');
            $t->index(['patient_id', 'study_uid']);
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $t) {
            $t->dropIndex(['patient_id', 'study_uid']);
            $t->dropColumn(['study_uid', 'series_uid', 'instance_number', 'modality', 'body_part']);
        });
    }
};
