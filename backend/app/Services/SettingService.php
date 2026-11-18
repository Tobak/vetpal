<?php

namespace App\Services;

use App\Repositories\SettingRepository;

/**
 * Settings of the site itself, each a row of `settings` and each switched in
 * the admin panel:
 *   - **maintenance**, which closes the app to everyone but administrators —
 *     they keep working, so that whoever switched it on can switch it off
 *     again (App\Http\Middleware\EnsureNotInMaintenance, and the app's own
 *     maintenance page);
 *   - **one login per account** [285], which puts the device that was signed
 *     in before out when somebody signs in somewhere else
 *     (App\Http\Middleware\EnsureSingleSession).
 *
 * Both are read **once per request** and both default to off, an unset row
 * and a '0' being the same answer: a setting nobody has ever switched cannot
 * be the thing that stops a clinic working.
 */
class SettingService
{
    public const MAINTENANCE = 'maintenance';

    public const SINGLE_SESSION = 'single_session';

    /** Read once per request: the middleware and the controllers all ask. */
    private ?bool $maintenance = null;

    private ?bool $singleSession = null;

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

    /** Whether an account may be signed in on one device at a time [285]. */
    public function singleSession(): bool
    {
        return $this->singleSession ??= $this->settings->get(self::SINGLE_SESSION) === '1';
    }

    public function setSingleSession(bool $on): bool
    {
        $this->settings->set(self::SINGLE_SESSION, $on ? '1' : '0');

        return $this->singleSession = $on;
    }
}
