<?php

namespace App\Listeners;

use App\Events\Acted;
use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Models\User;
use App\Services\ActivityService;
use App\Support\Tenant;
use LogicException;

/**
 * Writes the clinic's activity log [342] (App\Services\ActivityService):
 * a record created, changed or deleted, and the acts that are not record
 * saves (`Acted`).
 *
 * **Only a person's acts are logged.** Nothing is written where nobody is
 * signed in on the request — an artisan command, a seeder, the owners'
 * portal (whose sign-in is not the clinic's), and every unit test — or where
 * no clinic is being acted for. What the app does by itself as a consequence
 * of a save (stock moved, a reminder's dates made) is not a person's act and
 * raises nothing here.
 *
 * And only what somebody would want to read:
 * - **an import is one line** (`ImportService` raises `imported` with the
 *   count) and its rows (`$bulk`) none;
 * - **a record's parts fold into it** (`ActivityService::QUIET`);
 * - **a save that changed nothing is not an act** (`RecordSaved::$changed`).
 *
 * Auto-discovered: Laravel reads the event off each `handle…` method's type.
 */
class LogActivity
{
    public function __construct(private ActivityService $activity) {}

    public function handleSaved(RecordSaved $event): void
    {
        if ($event->bulk || ! $event->changed || in_array($event->table, ActivityService::QUIET, true)) {
            return;
        }
        $this->write($event->created ? 'created' : 'updated', $event->table, $event->id);
    }

    public function handleDeleted(RecordDeleted $event): void
    {
        if (in_array($event->table, ActivityService::QUIET, true)) {
            return;
        }
        // Named before it went (RecordService::delete): it cannot be named now.
        $this->write('deleted', $event->table, $event->id, $event->name ?? '');
    }

    public function handleActed(Acted $event): void
    {
        $this->write($event->action, $event->table, $event->id, $event->name, $event->detail);
    }

    private function write(string $action, ?string $table, ?string $id, ?string $name = null, ?string $detail = null): void
    {
        $request = request();
        $user = $request->user();
        if (! $user instanceof User || $user->is_admin || ! self::actingForAClinic()) {
            return;
        }
        $support = $request->hasSession() && $request->session()->has('impersonator_id');
        $this->activity->record($user, $support, $action, $table, $id, $name, $detail);
    }

    /** Whether a clinic's records are what this request is working in (UseTenant has run). */
    private static function actingForAClinic(): bool
    {
        try {
            Tenant::id();

            return true;
        } catch (LogicException) {
            return false;
        }
    }
}
