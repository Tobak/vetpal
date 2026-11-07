<?php

namespace Tests\Concerns;

use App\Models\PortalUser;
use App\Models\User;
use App\Repositories\RecordRepository;
use App\Services\PortalAuthService;
use App\Services\ReferenceDataService;
use App\Support\Tenant;

/**
 * Helpers for feature tests on the clinic database: reference species and
 * breeds, records with generated IDs (exactly as the app creates them), and
 * a signed-in API user.
 */
trait CreatesClinicRecords
{
    protected User $user;

    /** A user with the standard species and breeds, whose clinic the test works in (App\Support\Tenant). */
    protected function seedClinic(): void
    {
        $this->user = User::factory()->create(['email' => 'vet@example.com', 'password' => 'secret-pass']);
        Tenant::set($this->user->id);
        app(ReferenceDataService::class)->seedIfEmpty();
    }

    /** Another user with a clinic of their own (their species and breeds), for checking the two never mix. */
    protected function otherClinic(string $email = 'other@example.com'): User
    {
        $other = User::factory()->create(['email' => $email, 'password' => 'secret-pass']);
        Tenant::act($other->id, fn () => app(ReferenceDataService::class)->seedIfEmpty());

        return $other;
    }

    /**
     * Someone invited into a clinic: a login of their own, working in that
     * clinic's records rather than in one of their own
     * (App\Services\ClinicUserService). Defaults to the test's own clinic.
     */
    protected function subUser(?User $clinic = null, string $email = 'nurse@example.com'): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => 'secret-pass']);
        $user->clinic_id = ($clinic ?? $this->user)->id;
        $user->save();

        return $user;
    }

    /** API requests as the signed-in test user (Sanctum). */
    protected function api(): static
    {
        return $this->actingAs($this->user, 'sanctum');
    }

    /**
     * An animal's owner with a portal account (App\Services\PortalAuthService).
     * The address is the whole of the link to a clinic's records, so it has to
     * be the one some clinic has on an owner's row.
     */
    protected function portalUser(string $email = 'maria@example.com', string $name = 'Μαρία Παπαδοπούλου'): PortalUser
    {
        // The same address is the same account — the column is unique, and a test
        // asking for the owner twice means the one owner.
        return PortalUser::firstWhere('email', $email)
            ?? PortalUser::factory()->create(['email' => $email, 'name' => $name]);
    }

    /**
     * API requests as an owner reading the portal: the 'portal' guard, never
     * Sanctum's — and with the moment the session began, which a real sign-in
     * writes and App\Http\Middleware\EnsurePortalSession insists on.
     */
    protected function portal(?PortalUser $owner = null): static
    {
        // The account **first**, and the session stamped after it. The factory
        // writes password_set_at = now(), EnsurePortalSession compares the two
        // to the second, and a chain stamping the session in its own arguments
        // took that moment before the row existed: the two now()s straddling a
        // second boundary made the session older than the password it was made
        // with, and the request answered 401 «Your password was changed».
        // About one whole-suite run in a thousand, and never reproducible on
        // its own.
        $owner ??= $this->portalUser();

        // From the app's own origin, or Sanctum starts no session at all for an API
        // request — and the portal's session is where the moment it began is kept.
        return $this->withHeaders(['Referer' => 'http://localhost/'])
            ->withSession([PortalAuthService::SINCE => now()->format('Y-m-d H:i:s')])
            ->actingAs($owner, 'portal');
    }

    /** API requests as someone else — a colleague of the clinic, or another clinic. */
    protected function apiAs(User $user): static
    {
        return $this->actingAs($user, 'sanctum');
    }

    /**
     * Insert a record with a generated ID, as the app does; returns the stored row.
     *
     * @return \stdClass
     */
    protected function create(string $table, array $data): object
    {
        $records = app(RecordRepository::class);

        return (object) $records->find($table, $records->insertWithNewId($table, $data));
    }

    /**
     * The clinic's first consultation room. Every clinic is seeded with one
     * (App\Services\ReferenceDataService), and create() writes straight through
     * the repository, so an appointment made here needs it spelt out — the app's
     * own save fills it in by itself ('default_first'). The room_user_id beside
     * it is Tenant::row()'s own doing.
     */
    protected function roomId(): string
    {
        return Tenant::table('rooms')->orderBy('room_id')->value('room_id');
    }

    protected function speciesId(string $nameEn): string
    {
        return Tenant::table('species')->where('name_en', $nameEn)->value('species_id');
    }

    protected function breedId(string $speciesEn, string $nameEn): string
    {
        return Tenant::table('breeds')->where('species_id', $this->speciesId($speciesEn))->where('name_en', $nameEn)->value('breed_id');
    }

    /**
     * A dog called Λούνα, owned by Μαρία Παπαδοπούλου — an owner who can be
     * reached both ways: a Greek mobile, and an email address she has
     * confirmed, since nothing is sent to one she hasn't
     * (App\Services\OwnerEmailService). A test about the unconfirmed state
     * takes the address out of email_confirmed_as itself.
     *
     * @return \stdClass
     */
    protected function makePatient(array $overrides = []): object
    {
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'phone' => '306900000001', 'email' => 'maria@example.com',
            'email_confirmed_as' => 'maria@example.com', 'email_confirmed_at' => now()->format('Y-m-d H:i:s')]);

        return $this->create('patients', $overrides + ['owner_id' => $owner->owner_id, 'name' => 'Λούνα', 'species_id' => $this->speciesId('Dog')]);
    }
}
