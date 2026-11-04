<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owners' portal: an animal's owner reading their own pets' records, at
 * every clinic that lists them (App\Services\PortalService).
 *
 * A table of its own rather than a users row, and a guard of its own beside
 * the clinic's (config/auth.php). users.clinic_id answers "which one clinic
 * do I work in", and that is the seam every query in the app goes through
 * (App\Support\Tenant); an owner reads a slice of several clinics and works
 * in none of them, so there is no answer it could give. users.email is also
 * unique across the whole of VetPal, and the same address has to be able to
 * be both a clinic's colleague and somebody's client — a vet is a client of
 * another practice.
 *
 * What identifies them is the address the clinic already keeps on the owner's
 * record, which is why owners.email is indexed here: it is resolved on every
 * portal request (App\Support\PortalOwner). Nothing is stored that says which
 * owner rows an account belongs to — the address is the link, so a clinic
 * changing it needs no second place put right, and an account no clinic lists
 * any more is deleted (App\Listeners\ForgetPortalAccount).
 *
 * portal_links is the one-time link that sets a password, and it is one flow
 * for both signing up and forgetting a password: prove you can read mail at
 * the address, then choose a password — making the account if there is none.
 * It is kept exactly as a clinic's invitation is (clinic_invitations): only
 * the sha256 of the token, which is unique because the link is the whole of
 * a public request, NULL once spent so a link works exactly once, and one
 * live link per address, a new one stopping the one before it.
 *
 * No CHECK constraints: the schema has to install on plain MySQL 8 as well
 * as MariaDB (SKILLS §2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // What they sign in with, and the whole of their link to a clinic's records.
            $table->string('email')->unique();
            $table->string('password');
            // When the password was last set. A portal session carries the moment
            // it began, and App\Http\Middleware\EnsurePortalSession turns away one
            // older than this — which is how changing or resetting a password signs
            // every other device out. The clinic's side does it by deleting the
            // other `sessions` rows (UserRepository::endOtherSessions), which can't
            // work here: Laravel fills sessions.user_id from the default guard
            // alone, so a portal session leaves it null and cannot be found again.
            $table->timestamp('password_set_at')->nullable();
            // The language they read the portal in; null until they choose one.
            $table->string('locale', 5)->nullable();
            $table->timestamps();
        });

        Schema::create('portal_links', function (Blueprint $table) {
            $table->id();
            // One live link per address — a new one replaces it (upsert), which is
            // also what stops the link sent before it.
            $table->string('email')->unique();
            // sha256 of the token, hex; NULL once the link has been spent.
            $table->char('token', 64)->nullable()->unique();
            $table->timestamp('token_at')->nullable();
            $table->timestamps();
        });

        Schema::table('owners', function (Blueprint $table) {
            // Every portal request asks which clinics list this address.
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->dropIndex(['email']);
        });
        Schema::dropIfExists('portal_links');
        Schema::dropIfExists('portal_users');
    }
};
