<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A clinic's forgotten password (App\Services\PasswordResetService) keeps its
 * one-time links in Laravel's own password_reset_tokens — one row per address,
 * the address being the key — and finds a link by the sha256 of its token, as
 * every one-time link here is found. So the hash is unique and indexed, like
 * portal_links' and clinic_invitations'. Nothing was written to the table
 * before this, so there is nothing to clean up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->string('token', 64)->change();
            $table->unique('token');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropUnique(['token']);
            $table->string('token')->change();
        });
    }
};
