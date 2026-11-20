<?php

namespace App\Support;

/**
 * Who a signed-in portal reader is, in the clinics' own terms: the
 * (clinic, owner) pairs whose owner row carries their email address.
 *
 * This is the portal's whole answer to the question App\Support\Tenant
 * answers for a clinic — but it is a **set**, because an owner is a client of
 * however many practices list them, and it is worked out from the address on
 * every request rather than stored: a clinic changing the email changes what
 * the portal shows, with nothing anywhere to put right.
 *
 * Every query the portal makes is narrowed to these pairs
 * (App\Repositories\PortalRepository), and both halves of the key are always
 * compared — the clinic **and** the owner — exactly as Tenant::on does for a
 * clinic's own joins. Codes repeat between clinics (O001 is every clinic's
 * first owner), so a pair is the only thing that means one owner.
 *
 * It is read two ways. For what the portal **shows**, only clinics that are
 * open count: a deactivated account, or one whose cancelled subscription has
 * run out, shows nothing, which is the door App\Http\Middleware\EnsureClinicOpen
 * closes on the clinic itself. For whether the account should exist at all,
 * every clinic counts, closed ones included — a practice switched off for a
 * fortnight must not destroy its clients' portal accounts.
 */
final class PortalOwner
{
    /**
     * @param  string  $email  the address they signed in with, which is the link to every row
     * @param  list<object>  $rows  one per (clinic, owner): user_id, owner_id and the clinic's own details
     */
    private function __construct(public readonly string $email, public readonly array $rows) {}

    /**
     * @param  array<array-key, object>  $rows  as App\Repositories\PortalRepository::ownersByEmail
     *                                          reads them; kept as a list, so a set someone has
     *                                          filtered is one too
     */
    public static function of(string $email, array $rows): self
    {
        return new self(mb_strtolower(trim($email)), array_values($rows));
    }

    /** Nobody lists this address: there is nothing to show, and nothing to be signed in for. */
    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /**
     * The pairs a query is narrowed to.
     *
     * @return list<array{user_id: int, owner_id: string}>
     */
    public function pairs(): array
    {
        return array_map(fn (object $row) => [
            'user_id' => (int) $row->user_id,
            'owner_id' => (string) $row->owner_id,
        ], $this->rows);
    }

    /** Which owner this reader is at that clinic, or null if they are not one of its clients. */
    public function ownerAt(int $clinicId): ?string
    {
        foreach ($this->rows as $row) {
            if ((int) $row->user_id === $clinicId) {
                return (string) $row->owner_id;
            }
        }

        return null;
    }

    /**
     * What that clinic calls this reader: the name on its own owner row, which
     * is what a sheet printed from its records is headed with — a practice
     * writes «Μαρία Παπαδοπούλου» and another «Μ. Παπαδοπούλου», and each
     * prints what it holds. Null where they are not its client.
     */
    public function nameAt(int $clinicId): ?string
    {
        foreach ($this->rows as $row) {
            if ((int) $row->user_id === $clinicId) {
                return isset($row->name) ? (string) $row->name : null;
            }
        }

        return null;
    }

    /** One clinic's pair alone, for a page about one clinic's record; empty where it is not theirs. */
    public function at(int $clinicId): self
    {
        return new self($this->email, array_values(array_filter(
            $this->rows, fn (object $row) => (int) $row->user_id === $clinicId)));
    }

    /**
     * The practices this reader is a client of, as the portal names them: the
     * clinic's own name, and how to reach it when they want to ask something —
     * its email, phone and street address, as on its letterhead. The portal
     * itself sends nothing to a clinic. A detail the clinic has not filled in
     * is null and never invented.
     *
     * @return list<array{id: int, name: string, email: string, phone: ?string, address: ?string, town: ?string, postal_code: ?string}>
     */
    public function clinics(): array
    {
        $clinics = [];
        foreach ($this->rows as $row) {
            $clinics[(int) $row->user_id] = [
                'id' => (int) $row->user_id,
                'name' => (string) $row->clinic,
                'email' => (string) ($row->clinic_email ?? ''),
                'phone' => self::filled($row->clinic_phone ?? null),
                'address' => self::filled($row->clinic_address ?? null),
                'town' => self::filled($row->clinic_town ?? null),
                'postal_code' => self::filled($row->clinic_postal_code ?? null),
            ];
        }

        return array_values($clinics);
    }

    /** A letterhead column as said, or null where it is empty. */
    private static function filled(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
