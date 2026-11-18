<?php

namespace Tests\Feature\Http\Middleware;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesClinicRecords;
use Tests\Concerns\MakesUploads;
use Tests\TestCase;

/**
 * A file opened in a new tab, over the whole stack
 * (App\Http\Middleware\StatefulApi).
 *
 * The one thing being tested here is the **absence of a referrer**: every
 * other test in the suite asks as the app does, through
 * Tests\Concerns\CreatesClinicRecords, which sets one because Sanctum reads
 * no session without it. A browser opening a link does not always send one —
 * on a phone it mostly does not — and an owner was shown
 * `{"message":"Unauthenticated."}` where their vet's PDF should have been.
 */
class StatefulApiTest extends TestCase
{
    use CreatesClinicRecords, MakesUploads, RefreshDatabase;

    private object $pet;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->seedClinic();
        $owner = $this->create('owners', ['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com',
            'phone' => '6900000001']);
        $this->pet = $this->create('patients', ['owner_id' => $owner->owner_id, 'name' => 'Λούνα',
            'species_id' => $this->speciesId('Dog')]);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function test_an_owner_opens_a_shared_file_from_a_link_with_no_referrer(): void
    {
        $id = $this->shareAFile();

        $this->portal()->asALink()->get("/api/portal/files/$id")
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_the_clinic_opens_its_own_the_same_way(): void
    {
        $id = $this->shareAFile();

        $opened = $this->api()->asALink()->get("/api/attachments/$id/file");

        $opened->assertOk()->assertHeader('content-type', 'application/pdf');
        // The clinic's own guard holds the vet in the test's app whether a
        // session was read or not, so the session cookie coming back is what
        // says this request was read as ours and not as a token client's.
        $this->assertNotNull($opened->getCookie((string) config('session.cookie')));
    }

    /** Nothing of ours in the request: unchanged, and no session is made for it. */
    public function test_a_stranger_with_no_cookie_is_still_turned_away(): void
    {
        $turned = $this->get('/api/portal/me');

        $turned->assertUnauthorized();
        $this->assertNull($turned->getCookie((string) config('session.cookie')),
            'a request with neither a referrer nor a cookie must not start a session');
    }

    /** The cookie's name is enough to look for a session; its value decides nothing here. */
    public function test_a_cookie_of_ours_is_what_makes_the_session_read(): void
    {
        $asked = $this->withCookie((string) config('session.cookie'), 'not-a-session-at-all')
            ->get('/api/portal/me');

        // Nonsense in, nobody signed in — but the session was started for it,
        // which is the whole difference from the test above.
        $asked->assertUnauthorized();
        $this->assertNotNull($asked->getCookie((string) config('session.cookie')));
    }

    /**
     * The next request as a **browser opening a link** makes it: the session
     * cookie and no referrer at all.
     *
     * The value of the cookie is nothing — the session itself is the test
     * app's (Tests\Concerns\CreatesClinicRecords), which is why every other
     * test gets by without one. What is being tested is that its presence is
     * what makes the session read, now that there is no referrer to say so.
     */
    private function asALink(): static
    {
        return $this->withoutHeader('Referer')
            ->withCookie((string) config('session.cookie'), 'the-reader-has-one');
    }

    /** A pet's file, shared with its owner: the clinic uploads it and ticks the box. */
    private function shareAFile(): int
    {
        $id = (int) $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments", [
            'file' => $this->pdf(), 'kind' => 'lab', 'title' => 'Αιματολογικές',
        ])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/patients/{$this->pet->patient_id}/attachments/share",
            ['ids' => [$id], 'shared' => true])->assertOk();

        return $id;
    }
}
