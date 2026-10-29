<?php

namespace App\Services;

use App\Repositories\NotificationRepository;
use App\Repositories\RecordRepository;
use App\Support\Notifiable;
use App\Support\Registry;
use Carbon\CarbonImmutable;

/**
 * Recurring reminders → dated notifications.
 *
 * A reminder repeats every N days + M months + Y years (all 0 = once) from
 * its first date, up to its end date or its number of times, whichever comes
 * first — never more than 50 years on. Each
 * occurrence is a row in `notifications`. Occurrence n is computed from the
 * first date (first + n × interval), so a reminder on the 31st of every
 * month falls on the 30th/28th in short months without drifting.
 *
 * A notification is shown on the dashboard from a week before its date until
 * that day; rows stay in the database, so past days can still be looked at.
 */
class NotificationService
{
    public const MAX_YEARS = 50;

    public const MAX_MONTHS = self::MAX_YEARS * 12;

    public const MAX_DAYS = 18262; // 50 years

    /** How many days before its date a notification starts to show. */
    public const SHOW_DAYS_BEFORE = 7;

    /** The most times a reminder can repeat: daily for 50 years. */
    public const MAX_OCCURRENCES = self::MAX_DAYS + 1;

    public function __construct(private RecordRepository $records, private NotificationRepository $notifications) {}

    /**
     * Rules across a reminder's fields (the Registry's 'validator'): the
     * interval is at most 50 years, a one-time reminder isn't given a number
     * of times, and the end date is not before the first date nor more than
     * 50 years after it.
     *
     * @return string[] user-facing errors
     */
    public function rowErrors(array $data): array
    {
        $errors = [];
        $start = $this->date($data['start_date'] ?? null);
        $base = $start ?? CarbonImmutable::today();
        if ($this->step($base, 1, $data) > $base->addYears(self::MAX_YEARS)) {
            $errors[] = __('The repeat interval can be at most :max years', ['max' => self::MAX_YEARS]);
        }
        if ((int) ($data['occurrences'] ?? 0) > 1 && ! $this->repeats($data)) {
            $errors[] = __('To repeat it more than once, set how often (days, months or years)');
        }
        $until = $this->date($data['until_date'] ?? null);
        if ($start && $until) {
            $label = fn ($f) => Registry::fieldLabel('reminders', $f);
            if ($until < $start) {
                $errors[] = __('«:field» can\'t be before «:other»', ['field' => $label('until_date'), 'other' => mb_strtolower($label('start_date'))]);
            } elseif ($until > $start->addYears(self::MAX_YEARS)) {
                $errors[] = __('«:field» can be at most :max years after «:other»', ['field' => $label('until_date'), 'max' => self::MAX_YEARS, 'other' => mb_strtolower($label('start_date'))]);
            }
        }

        return $errors;
    }

    /**
     * The dates a reminder falls on: its first date, then every interval
     * until its end date, its number of times or 50 years on, whichever
     * comes first.
     *
     * @return string[] Y-m-d dates, ascending
     */
    public function occurrences(array $reminder): array
    {
        $start = $this->date($reminder['start_date'] ?? null);
        if (! $start) {
            return [];
        }
        $end = $start->addYears(self::MAX_YEARS);
        $until = $this->date($reminder['until_date'] ?? null);
        if ($until && $until < $end) {
            $end = $until;
        }
        $repeats = $this->repeats($reminder);
        $times = min((int) ($reminder['occurrences'] ?? 0) ?: self::MAX_OCCURRENCES, self::MAX_OCCURRENCES);

        $dates = [];
        for ($n = 0; $n < $times; $n++) {
            $date = $this->step($start, $n, $reminder);
            if ($date > $end) {
                break;
            }
            $dates[] = $date->format('Y-m-d');
            if (! $repeats) {
                break; // a one-time notification
            }
        }

        return $dates;
    }

    /** Replace a reminder's notifications with freshly generated ones; returns how many. */
    public function regenerate(string $reminderId): int
    {
        $reminder = $this->records->find('reminders', $reminderId);
        if (! $reminder) {
            return 0;
        }
        $dates = $this->occurrences($reminder);
        $this->notifications->replaceForReminder($reminderId, $reminder['patient_id'], $dates);

        return count($dates);
    }

    /**
     * Notifications shown on the dashboard for $date: due from that day up to
     * a week later, each with how many days are left and its place in its
     * reminder's series (number of total: 2/3). With $vetId only the
     * reminders that name that vet, for a dashboard filtered to one doctor.
     */
    public function shownOn(CarbonImmutable $date, ?string $vetId = null): array
    {
        $to = $date->addDays(self::SHOW_DAYS_BEFORE);

        return array_map(fn (object $n) => [
            'id' => (int) $n->id,
            'due_date' => $n->due_date,
            'days_left' => (int) $date->diffInDays(CarbonImmutable::parse($n->due_date)),
            'number' => (int) $n->number,
            'total' => (int) $n->total,
            'reminder_id' => $n->reminder_id,
            'title' => $n->title,
            'notes' => $n->notes,
            // The vet the reminder is for, by name (null: none chosen, or the vet is gone).
            'vet' => $n->vet,
            'patient_id' => $n->patient_id,
            'patient' => $n->patient,
            // The owner by code as well as by name: the dashboard links to their card.
            'owner_id' => $n->owner_id,
            'owner' => $n->owner,
            'owner_phone' => $n->owner_phone,
            // Whether the owner can be told about it at all: not once the day is gone,
            // not without an email or a mobile number to reach them on, and not at an
            // address the owner hasn't confirmed.
            'can_sms' => Notifiable::can('sms', $n->due_date, $n->owner_email, $n->owner_confirmed_email, $n->owner_phone),
            'can_email' => Notifiable::can('email', $n->due_date, $n->owner_email, $n->owner_confirmed_email, $n->owner_phone),
            // Whether the channel reaches this owner at all: no mobile, no SMS icon.
            'reach_sms' => Notifiable::reaches('sms', $n->owner_email, $n->owner_phone),
            'reach_email' => Notifiable::reaches('email', $n->owner_email, $n->owner_phone),
            // An address only waiting to be confirmed: the button says so.
            'email_unconfirmed' => Notifiable::hasEmail($n->owner_email)
                && ! Notifiable::byEmail($n->owner_email, $n->owner_confirmed_email),
            // When the owner was told about this occurrence, per channel (null: not yet).
            'sms_sent_at' => $n->sms_sent_at === null ? null : substr((string) $n->sms_sent_at, 0, 16),
            'email_sent_at' => $n->email_sent_at === null ? null : substr((string) $n->email_sent_at, 0, 16),
        ], $this->notifications->dueBetween($date->format('Y-m-d'), $to->format('Y-m-d'), $vetId));
    }

    private function repeats(array $interval): bool
    {
        return (int) ($interval['every_days'] ?? 0) || (int) ($interval['every_months'] ?? 0) || (int) ($interval['every_years'] ?? 0);
    }

    /** first + n × (years, months, days). Year and month steps never overflow into the next month (29 Feb → 28 Feb). */
    private function step(CarbonImmutable $start, int $n, array $interval): CarbonImmutable
    {
        return $start->addYearsNoOverflow($n * (int) ($interval['every_years'] ?? 0))
            ->addMonthsNoOverflow($n * (int) ($interval['every_months'] ?? 0))
            ->addDays($n * (int) ($interval['every_days'] ?? 0));
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10)) ?: null;
    }
}
