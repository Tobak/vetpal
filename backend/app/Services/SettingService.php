<?php

namespace App\Services;

use App\Repositories\SettingRepository;

/**
 * Settings of the site itself. Only one so far: maintenance, which closes the
 * app to everyone but administrators — they keep working, so that whoever
 * switched it on can switch it off again (App\Http\Middleware\EnsureNotInMaintenance,
 * and the app's own maintenance page).
 */
class SettingService
{
    public const MAINTENANCE = 'maintenance';

    /** Read once per request: the middleware and the controllers all ask. */
    private ?bool $maintenance = null;

    public function __construct(private SettingRepository $settings) {}

    public function maintenance(): bool
    {
        return $this->maintenance ??= $this->settings->get(self::MAINTENANCE) === '1';
    }

    public function setMaintenance(bool $on): bool
    {
        $this->settings->set(self::MAINTENANCE, $on ? '1' : '0');

        return $this->maintenance = $on;
    }
}
