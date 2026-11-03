<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * Every clinic that existed before rooms did gets one, and every appointment of
 * it is booked into that room.
 *
 * Site-wide, like the other data migrations: outside the tenant
 * (App\Support\Tenant), there being no one clinic this is about. Only the
 * account holders (clinic_id IS NULL) are clinics — a colleague invited in
 * works in the owner's records and holds none of their own.
 *
 * A clinic with no rooms has no room codes either, so the room is always W001.
 * The name is written in the clinic's **own** language, once, here: a record is
 * the clinic's data and is never translated afterwards, which is why this is a
 * row per clinic rather than one INSERT … SELECT.
 *
 * room_id and room_user_id are written in the same statement. A composite
 * foreign key with one half NULL is not checked, so setting the code alone
 * would pass the key and leave behind a link the app reads as cleared.
 *
 * Not reversible on its own: the rooms and the links go with the migration
 * before this one, which drops both columns and the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('users')->whereNull('clinic_id')->orderBy('id')->get(['id', 'locale']) as $clinic) {
            if (DB::table('rooms')->where('user_id', $clinic->id)->exists()) {
                continue;
            }
            DB::table('rooms')->insert([
                'user_id' => $clinic->id,
                'room_id' => 'W001',
                'name' => Lang::get('Room 1', [], $clinic->locale ?: config('app.locale')),
            ]);
            DB::table('appointments')->where('user_id', $clinic->id)->whereNull('room_id')
                ->update(['room_id' => 'W001', 'room_user_id' => $clinic->id]);
        }
    }

    public function down(): void
    {
        // Nothing: the rooms and the links go with the migration before this one.
    }
};
