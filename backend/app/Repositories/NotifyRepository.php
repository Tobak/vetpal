<?php

namespace App\Repositories;

use App\Support\Tenant;

/**
 * Whether the owner has been told about an appointment or about one
 * occurrence of a reminder, by SMS and by email (sms_sent_at, email_sent_at).
 *
 * The two things that can be notified, and the two channels, are the constant
 * maps below: a caller names one of their keys, never a table or a column, so
 * nothing from a request can reach the SQL as an identifier. Rows are found
 * through Tenant, so one clinic can never mark another's.
 */
class NotifyRepository
{
    /** What can be notified: its table and the column its key is in. */
    public const ABOUT = [
        'appointment' => ['appointments', 'appointment_id'],
        'notification' => ['notifications', 'id'],
    ];

    /** How the owner was told, and the column that remembers it. */
    public const CHANNELS = ['sms' => 'sms_sent_at', 'email' => 'email_sent_at'];

    /** When this one was notified through each channel; null when there is no such row in this clinic. */
    public function sentAt(string $about, string $id): ?object
    {
        [$table, $key] = self::ABOUT[$about];

        return Tenant::table($table)->where($key, $id)->first(array_values(self::CHANNELS));
    }

    /**
     * Mark it as notified at $at through $channel, leaving the other channel
     * as it was. Nothing is returned: the row is looked up before this
     * (sentAt), and a count of changed rows would be 0 for a stamp that is
     * the same to the second as the one already there.
     */
    public function stamp(string $about, string $id, string $channel, string $at): void
    {
        [$table, $key] = self::ABOUT[$about];

        Tenant::table($table)->where($key, $id)->update([self::CHANNELS[$channel] => $at]);
    }
}
