<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A package of SMS a clinic has picked and is about to pay for
 * (App\Services\SmsOrderService).
 *
 * The order exists because paying is now what credits the account: picking a
 * package writes a row here and sends the clinic to the payment page, and
 * only the payment itself calls App\Services\SmsService::credit(). Nothing is
 * really charged — no provider is connected — but the shape is the one a real
 * redirect-and-return needs, so connecting one later is the payment step
 * alone.
 *
 * Only the hash of the token is kept, as with an owner's confirmation link
 * (owners.email_token) and a clinic's invitation (clinic_invitations.token):
 * the token itself exists nowhere but in the address of the payment page.
 *
 * Unlike those two it is NOT nulled once spent, and that is deliberate. There
 * the hash is the only credential on a *public* route, so a live hash is a
 * live key. Here the route is behind the session, the account holder
 * (App\Http\Middleware\EnsureClinicOwner) and a `where user_id = ?`, so the
 * token is a reference and not a key — and nulling it would make "you have
 * already paid this" and "there is no such payment" the same 404 the moment
 * the clinic pressed Back or refreshed the page.
 *
 * What makes the payment happen exactly once is `paid_at`: the claim is one
 * conditional UPDATE (SmsOrderRepository::claim), so of two requests arriving
 * together exactly one moves the row and exactly one credits.
 *
 * price_cents is what was quoted when the order was made, so a pending order
 * can never be paid at a price other than the one on screen. Billing does NOT
 * read it: App\Services\BillingService prices every package afresh from
 * SmsService::PACKAGES, because no rate is ever stored in VetPal (SKILLS §2).
 * The two are allowed to differ for an old order, and neither is wrong.
 *
 * No CHECK constraints: the schema has to install on plain MySQL 8 as well as
 * MariaDB (SKILLS §2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_orders', function (Blueprint $table) {
            // A table about accounts rather than one of a clinic's records, so
            // the ordinary auto-increment id and not the Registry's VARCHAR(30).
            $table->id();
            // The clinic paying — always an owner, never a sub-user.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // How many the package holds, and what it was quoted at.
            $table->unsignedInteger('sms');
            $table->unsignedInteger('price_cents');
            // sha256 of the token in the /pay/<token> address, hex. Kept after payment.
            $table->char('token', 64)->unique();
            $table->dateTime('expires_at');
            // The claim: NULL until the one UPDATE that credits the account.
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            // Clearing a clinic's abandoned orders, and counting what it owes.
            $table->index(['user_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_orders');
    }
};
