<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A phone lent to a desktop as its scanner [455] (App\Services\ScanRelayService):
 * the pairing belongs to one signed-in **session** of one person, never to a
 * clinic's records, and the phone holds no session of its own — so «one login
 * per account» is untouched by it.
 *
 * Only hashes are kept: `token` is the sha256 of what the desktop's QR code
 * carries, `device` the sha256 of the secret the first phone to open it was
 * handed, so a photo of the code taken later scans nothing. The codes wait in
 * `scan_codes` until the desktop's poll takes them, and go with their pairing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_pairings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('session_id', 255)->index();
            $table->char('token', 64)->unique();
            $table->char('device', 64)->nullable();
            $table->dateTime('expires_at')->index();
            $table->dateTime('created_at');
        });

        Schema::create('scan_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pairing_id')->constrained('scan_pairings')->cascadeOnDelete();
            $table->string('code', 255);
            $table->dateTime('created_at');
            $table->index(['pairing_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_codes');
        Schema::dropIfExists('scan_pairings');
    }
};
