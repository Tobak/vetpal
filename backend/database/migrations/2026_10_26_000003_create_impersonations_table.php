<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin "log in as account": one row per impersonation. It is both the
 * one-time token (short-lived, single-use, token_hash cleared once spent)
 * and the audit trail (which admin opened which account, when it started
 * and ended). See App\Services\ImpersonationService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impersonations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            // sha256 of the one-time token; set null the moment it is spent, so it can't be reused.
            $table->string('token_hash', 64)->nullable()->unique();
            $table->dateTime('expires_at');             // the token is dead after this
            $table->dateTime('started_at')->nullable(); // when it was spent and the session began
            $table->dateTime('ended_at')->nullable();   // when the admin returned to their own account
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['admin_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impersonations');
    }
};
