<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every email address already in the clinics' records counts as confirmed.
 *
 * Confirming an address (the migration before this one) is new; the addresses
 * were typed in before anyone was ever asked. Leaving them unconfirmed would
 * stop every reminder and every appointment email a clinic has been sending
 * until each owner answered a link — the feature would arrive as a silence.
 * So what was there when it arrived is taken as confirmed, and only an address
 * entered or changed **after** it has to be answered for.
 *
 * It is written as the address itself (email_confirmed_as = email), like a real
 * confirmation, so there is one rule everywhere and nothing to special-case:
 * changing one of these addresses unconfirms it by itself, exactly as it would
 * a confirmed one. An address that is not a valid one is marked too and stays
 * unemailable all the same — App\Support\Notifiable asks whether it is an
 * address before it asks whose word it is.
 *
 * Any link that happened to be out is dropped: there is nothing left for it to
 * confirm.
 *
 * Site-wide, like the other data migrations: every clinic's owners, outside the
 * tenant (App\Support\Tenant), there being no one clinic this is about.
 *
 * Not reversible. Rolling it back would unconfirm addresses owners have since
 * confirmed for real, and nothing here can tell the two apart — the column is
 * the only record of either.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::update('UPDATE `owners`
            SET `email_confirmed_as` = `email`, `email_confirmed_at` = ?,
                `email_token` = NULL, `email_token_for` = NULL, `email_token_at` = NULL
            WHERE `email` IS NOT NULL AND `email` <> ?
              AND (`email_confirmed_as` IS NULL OR `email_confirmed_as` <> `email`)', [now()->format('Y-m-d H:i:s'), '']);
    }

    public function down(): void
    {
        // Nothing: see the note above. What was confirmed stays confirmed.
    }
};
