<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\ClinicInvitationRepository;
use App\Services\AuthService;
use App\Services\ClinicUserService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesClinicRecords;
use Tests\TestCase;

/**
 * Inviting a colleague against the real database: what the rows look like
 * afterwards, and the things a request can't show — that accepting makes no
 * second clinic, and that a refused answer spends nothing.
 */
class ClinicUserServiceTest extends TestCase
{
    use CreatesClinicRecords, RefreshDatabase;

    private ClinicUserService $service;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['mail.test_to.address' => null, 'mail.locale' => null, 'app.url' => 'https://vetpal.net/backend/public']);
        $this->seedClinic();
        Tenant::set(null);
        $this->service = app(ClinicUserService::class);
    }

    private function invite(string $email = 'nurse@example.com'): string
    {
        $this->service->invite($this->user, $email);
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages()->all();
        $sent = end($messages)->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $sent);
        preg_match('~/join/([0-9a-f]{64})~', (string) $sent->getHtmlBody(), $m);

        return $m[1] ?? '';
    }

    private function accept(string $token, string $name = 'Night Nurse'): array
    {
        return $this->service->accept(Request::create('/'), $token, $name, 'Trumpet-Harbour-71');
    }

    public function test_only_the_hash_of_a_token_is_ever_stored(): void
    {
        $token = $this->invite();

        $this->assertSame(hash('sha256', $token), DB::table('clinic_invitations')->value('token'));
        $this->assertNotSame('', $token);
    }

    public function test_accepting_makes_a_colleague_of_the_clinic_and_no_clinic_of_their_own(): void
    {
        $before = Tenant::act((int) $this->user->id, fn () => Tenant::table('species')->count());
        $this->assertGreaterThan(0, $before, 'the clinic has its reference data');

        $this->accept($this->invite());
        $nurse = User::where('email', 'nurse@example.com')->firstOrFail();

        $this->assertSame((int) $this->user->id, (int) $nurse->clinic_id);
        // No clinic was seeded for them: they work in the one that asked them.
        $this->assertSame(0, DB::table('species')->where('user_id', $nurse->id)->count());
        $this->assertSame($before, Tenant::act((int) $this->user->id, fn () => Tenant::table('species')->count()));
    }

    public function test_the_invitation_remembers_who_it_turned_into(): void
    {
        $this->accept($this->invite());
        $nurse = User::where('email', 'nurse@example.com')->firstOrFail();
        $row = DB::table('clinic_invitations')->first();

        $this->assertSame((int) $nurse->id, (int) $row->accepted_user_id);
        $this->assertNotNull($row->accepted_at);
        // The link is spent in the same breath.
        $this->assertNull($row->token);
    }

    public function test_a_link_can_only_be_answered_once(): void
    {
        $token = $this->invite();
        $this->accept($token);

        $this->expectException(RecordException::class);
        try {
            $this->accept($token, 'Someone Else');
        } finally {
            $this->assertSame(1, User::where('email', 'nurse@example.com')->count());
        }
    }

    /**
     * The address is the invitation's own: whatever a request carries, the
     * account is made for the address the clinic actually vouched for.
     */
    public function test_the_account_is_made_for_the_address_that_was_invited(): void
    {
        $this->accept($this->invite('nurse@example.com'));

        $this->assertSame(1, User::where('email', 'nurse@example.com')->count());
    }

    public function test_removing_a_colleague_leaves_the_clinics_records_alone(): void
    {
        $this->accept($this->invite());
        $nurse = User::where('email', 'nurse@example.com')->firstOrFail();
        $owners = Tenant::act((int) $this->user->id, fn () => Tenant::table('owners')->count());

        $this->service->remove($this->user, (int) $nurse->id);

        $this->assertNull(User::find($nurse->id));
        $this->assertSame($owners, Tenant::act((int) $this->user->id, fn () => Tenant::table('owners')->count()));
        // Their invitation goes with them, so the address can be asked again.
        $this->assertSame(0, DB::table('clinic_invitations')->count());
    }

    public function test_a_removed_colleague_can_be_invited_again(): void
    {
        $this->accept($this->invite());
        $nurse = User::where('email', 'nurse@example.com')->firstOrFail();
        $this->service->remove($this->user, (int) $nurse->id);

        $this->accept($this->invite());

        $this->assertSame(1, User::where('email', 'nurse@example.com')->count());
    }

    public function test_the_clinic_sees_its_people_and_what_it_is_waiting_on(): void
    {
        $this->accept($this->invite('nurse@example.com'));
        $this->invite('second@example.com');

        $people = $this->service->people($this->user);

        $this->assertSame([true, false], array_column($people['people'], 'is_owner'));
        $this->assertSame(['second@example.com'], array_column($people['invitations'], 'email'));
    }

    /** Two clinics may ask the same person; whoever answers first takes the address. */
    public function test_the_second_clinic_to_ask_is_told_the_address_has_gone(): void
    {
        $other = $this->otherClinic();
        $mine = $this->invite('nurse@example.com');
        $this->service->invite($other, 'nurse@example.com');
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages()->all();
        preg_match('~/join/([0-9a-f]{64})~', (string) end($messages)->getOriginalMessage()->getHtmlBody(), $m);

        $this->accept($mine);

        try {
            $this->accept($m[1], 'Second');
            $this->fail('two accounts for one address');
        } catch (RecordException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertSame(1, User::where('email', 'nurse@example.com')->count());
    }

    public function test_an_invitation_goes_when_its_clinic_does(): void
    {
        $other = $this->otherClinic();
        app(ClinicUserService::class)->invite($other, 'theirs@example.com');
        $this->assertSame(1, DB::table('clinic_invitations')->where('user_id', $other->id)->count());

        $other->delete();

        $this->assertSame(0, DB::table('clinic_invitations')->count());
    }

    /** The colleague's own row carries no plan, space or SMS: those are the clinic's. */
    public function test_a_colleague_carries_none_of_the_clinics_money(): void
    {
        $this->accept($this->invite());
        $nurse = User::where('email', 'nurse@example.com')->firstOrFail();

        $this->assertNull($nurse->storage_limit);
        $this->assertSame(0, $nurse->paid_blocks);
        $this->assertSame(0, $nurse->sms_credits);
        $this->assertFalse($nurse->is_admin);
        // What the app shows them is the clinic's plan, not their row's.
        $this->assertSame($this->user->plan, app(AuthService::class)->publicUser($nurse)['plan']);
    }

    public function test_a_waiting_invitation_is_only_its_own_clinics(): void
    {
        $other = $this->otherClinic();
        app(ClinicUserService::class)->invite($other, 'theirs@example.com');
        $id = (int) DB::table('clinic_invitations')->where('user_id', $other->id)->value('id');

        $this->expectException(RecordException::class);
        $this->service->cancel($this->user, $id);
    }

    public function test_an_invitation_is_scoped_by_the_repository_to_its_clinic(): void
    {
        $other = $this->otherClinic();
        app(ClinicUserService::class)->invite($other, 'theirs@example.com');

        $this->assertSame([], app(ClinicInvitationRepository::class)->pending((int) $this->user->id));
    }
}
