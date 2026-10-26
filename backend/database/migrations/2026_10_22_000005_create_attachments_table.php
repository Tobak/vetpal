<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files kept for a patient — lab results, imaging, letters — optionally
 * tied to one visit (clinical history), and the patient's photo (kind
 * 'photo', one per patient). The files themselves are in
 * storage/app/private/attachments (App\Services\AttachmentService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $t) {
            $t->id();
            $t->string('patient_id', 30);
            $t->string('record_id', 30)->nullable();               // the visit it belongs to, if any
            $t->enum('kind', ['photo', 'lab', 'imaging', 'letter', 'other']);
            $t->string('title', 150);
            $t->date('document_date')->nullable();                  // the date on the document (lab report date…)
            $t->string('original_name', 255);
            $t->string('mime', 100);
            $t->unsignedInteger('size');                            // bytes
            $t->char('sha256', 64);
            $t->string('path', 255)->unique();                      // on the 'local' disk
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['patient_id', 'kind']);
            // A patient with files can't be deleted; a deleted visit leaves its files on the patient.
            $t->foreign('patient_id')->references('patient_id')->on('patients')->cascadeOnUpdate()->restrictOnDelete();
            $t->foreign('record_id')->references('record_id')->on('clinical_history')->cascadeOnUpdate()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
