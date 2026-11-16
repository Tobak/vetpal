<?php

namespace App\Listeners;

use App\Events\RecordDeleted;
use App\Events\RecordSaved;
use App\Repositories\RecordRepository;
use App\Services\PortalPushService;
use App\Support\PortalNews;
use App\Support\Registry;
use Throwable;

/**
 * What a clinic has just done, told to the animal's owner on their own
 * device (App\Services\PortalPushService).
 *
 * Four of the kinds are the four an open portal tab already notices by
 * polling (frontend/src/app/portal/portal-watch.ts) — an appointment booked,
 * an appointment moved, a reminder set, a document shared (that last one from
 * App\Services\AttachmentService, where the tick is) — and the point of doing
 * it here as well is the tab that is **closed**, which is every tab nearly
 * all of the time. The ones a tab could never see are an appointment **called
 * off** — it is simply gone from the list, and a disappearance is no proof of
 * a cancellation (portal-watch.ts says why) — and a prescription written. A
 * request **declined** is sent from where the clinic answers it
 * (App\Services\AppointmentRequestService), and the eighth thing that could
 * have been, a request **booked**, deliberately is not: the clinic makes the
 * appointment first, so BOOKED has already said it with the hour in it.
 *
 * Three rules, all of them about staying inside what the portal already is:
 *
 *   **Nothing on an import.** A file of five hundred appointments is five
 *     hundred rows, not five hundred pieces of news — the same reason
 *     App\Listeners\SendEmailConfirmation stands back from one.
 *   **A reminder on creation only.** Its occurrences are thrown away and
 *     remade on every save of the reminder (App\Services\NotificationService),
 *     and a clinic correcting a title would otherwise be sending the owner
 *     the same six reminders over again. $created is what says which this is;
 *     an empty $before cannot, that being also what a table nobody compares
 *     against looks like.
 *   **It never throws.** The record is saved by the time this runs, and an
 *     owner's phone is no reason to tell a clinic its work failed — exactly
 *     as App\Listeners\ForgetPortalAccount puts it.
 */
class PushToOwner
{
    public function __construct(private PortalPushService $push, private RecordRepository $records) {}

    public function handleSaved(RecordSaved $event): void
    {
        if ($event->bulk) {
            return;
        }
        $this->quietly(function () use ($event) {
            match ($event->table) {
                'appointments' => $this->appointmentSaved($event),
                'reminders' => $event->created ? $this->reminderSet($event->id) : null,
                'prescriptions' => $event->created ? $this->prescriptionWritten($event->id) : null,
                default => null,
            };
        });
    }

    /**
     * A record gone. Only an appointment is ever news — a deleted reminder or
     * prescription is the clinic putting its own records right, and an owner
     * told «your prescription is gone» could do nothing with it.
     *
     * The row comes from the event, because by now there is nothing left to
     * read: App\Services\RecordService hands the deleted row to the listeners
     * of a table with a 'notify' entry for exactly this.
     */
    public function handleDeleted(RecordDeleted $event): void
    {
        if ($event->table !== 'appointments' || $event->before === []) {
            return;
        }
        $this->quietly(fn () => $this->calledOff($event->before));
    }

    /* ------------------------------------------------------------ the news */

    /**
     * An appointment: booked, moved to another hour, or called off by being
     * cancelled.
     *
     * A save that changed neither the hour nor the status says nothing — a
     * clinic correcting the reason, or writing the end time in, is not news
     * to anybody. The comparison is against the row as it was, which the
     * Registry's 'notify' => 'retell' already makes RecordService hand over
     * for this very table (App\Listeners\ForgetNotified reads the same two
     * fields for the same reason).
     */
    private function appointmentSaved(RecordSaved $event): void
    {
        $row = $this->records->find('appointments', $event->id);
        if ($row === null) {
            return;
        }
        $was = $event->before;
        $status = (string) ($row['status'] ?? '');
        $at = (string) ($row['start_time'] ?? '');

        if ($status === 'cancelled') {
            // Only the moment it *becomes* cancelled: every later save of a
            // cancelled appointment would otherwise say it over again.
            if (($was['status'] ?? '') !== 'cancelled') {
                $this->calledOff($row);
            }

            return;
        }
        if ($status !== 'scheduled') {
            return; // completed, no-show: the clinic's own record of what happened
        }
        if ($event->created) {
            $this->tell('appointments', $row, PortalNews::BOOKED, $at);
        } elseif ($was !== [] && (string) ($was['start_time'] ?? '') !== $at) {
            $this->tell('appointments', $row, PortalNews::MOVED, $at);
        }
    }

    /** The one thing said about an appointment that is off, cancelled or deleted alike. */
    private function calledOff(array $row): void
    {
        $this->tell('appointments', $row, PortalNews::CALLED_OFF, (string) ($row['start_time'] ?? ''));
    }

    private function reminderSet(string $id): void
    {
        $row = $this->records->find('reminders', $id);
        if ($row !== null) {
            // The day it first falls on. The title is **not** sent: what an
            // animal is due for is the one medical word in this whole feature,
            // and it is one line down in the portal.
            $this->tell('reminders', $row, PortalNews::REMINDER, (string) ($row['start_date'] ?? ''));
        }
    }

    private function prescriptionWritten(string $id): void
    {
        $row = $this->records->find('prescriptions', $id);
        if ($row !== null) {
            // No date: it was written just now, and what is on it is not pushed.
            $this->tell('prescriptions', $row, PortalNews::PRESCRIPTION, '');
        }
    }

    /* --------------------------------------------------------------- inside */

    /**
     * Send it. The tag is the **record** and not the kind of news: booked,
     * moved and off are three things said about one appointment, so the
     * latest of them replaces the one before it in the tray instead of
     * stacking under it — an owner must not be left reading an hour that has
     * since changed beside the one it changed to.
     */
    private function tell(string $table, array $row, string $kind, string $when): void
    {
        $pk = Registry::get($table)['pk'];
        $this->push->aboutPet(
            (string) ($row['patient_id'] ?? ''),
            $kind,
            $when,
            $table.':'.($row[$pk] ?? ''),
        );
    }

    /** Whatever happens here, the clinic's save stands and the clinic hears nothing of it. */
    private function quietly(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
