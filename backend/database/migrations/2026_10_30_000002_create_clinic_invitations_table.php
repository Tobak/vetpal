<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An address a clinic has asked to join it, and the one-time link it was
 * asked with (App\Services\ClinicUserService).
 *
 * A table of its own rather than a half-made users row: a user's password is
 * NOT NULL, and an address nobody has accepted yet must not take up the
 * sign-in email — which is unique across the whole of VetPal — before anyone
 * has answered for it.
 *
 * Only the hash of the token is kept, as with an owner's confirmation link
 * (owners.email_token): the token itself exists nowhere but in the message.
 * It is unique because it is the whole of a public request — whoever follows
 * the link is signed in to nothing, so nothing else could find the row. NULL
 * once spent, which is what makes a link work exactly once.
 *
 * One live invitation per address per clinic: asking the same person again
 * replaces the token, which also stops the link sent before it. Two clinics
 * may invite the same address; whoever accepts first takes it, and the other
 * link then says so.
 *
 * No CHECK constraints: the schema has to install on plain MySQL 8 as well
 * as MariaDB (SKILLS §2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_invitations', function (Blueprint $table) {
            $table->id();
            // The clinic doing the asking — always an owner, never a sub-user.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            // sha256 of the token, hex; NULL once the link has been spent.
            $table->char('token', 64)->nullable()->unique();
            $table->timestamp('token_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            // Who it turned into. Kept so the clinic's list can say when someone joined.
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_invitations');
    }
};
