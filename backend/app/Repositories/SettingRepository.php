<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/** The site's settings table (key => value). Site-wide: never scoped to a clinic. */
class SettingRepository
{
    public function get(string $key): ?string
    {
        $value = DB::table('settings')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    public function set(string $key, ?string $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now()]);
    }
}
