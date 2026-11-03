<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Repositories\RecordRepository;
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
