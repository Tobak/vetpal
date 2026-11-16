<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A device an animal's owner has asked to be told on
 * (App\Services\PortalPushService).
 *
 * It is the owners' portal's **second** write, beside the appointment request
 * — and like that one it is not a record of anything a clinic did. It is the
 * owner's own browser saying "this is where to reach me", and it is keyed to
 * their portal account and to nothing in any clinic: there is no user_id here
 * and no (user_id, code) pair, because a device belongs to a reader and not
 * to a practice, and the same reader is a client of however many.
 *
 * Not a clinic table, therefore, and numbered as `notifications` is rather
 * than by the Registry.
 *
 * The row dies with the account by construction (cascade): closing it, and
 * App\Listeners\ForgetPortalAccount dropping it when the last clinic stops
 * listing the address, both take the devices with them without anything
 * having to remember to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portal_user_id')->constrained()->cascadeOnDelete();
            // Where the push goes: a URL at the browser maker's own service, of
            // no fixed length (Chrome's run past 200 characters, and nothing in
            // the standard caps them), so it is text and the index is below.
            $table->text('endpoint');
            // sha256 of the endpoint, hex: what makes this row *this* device, so
            // that subscribing twice from the same browser replaces rather than
            // doubles. The same shape the one-time links use, and for the same
            // reason — a long URL is not an index key.
            $table->char('endpoint_hash', 64)->unique();
            // The device's own keys, exactly as the browser handed them over
            // (base64url): its public key, and the shared secret the message is
            // encrypted with.
            $table->string('p256dh', 255);
            $table->string('auth', 255);
            $table->timestamp('created_at')->nullable();
            // When something was last sent here, which is the one thing worth
            // knowing about a device that is still listed and may be long gone.
            $table->timestamp('last_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_push_subscriptions');
    }
};
