<?php

namespace Tests\Feature\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\SmsRepository;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The SMS an account has, against the real database: what it is told it has
 * left, what we count as sent, and the two things that have to hold however
 * many messages go out at the same moment — a count is never lost, and a
 * message is never sent on credit the account doesn't have.
 */
class SmsServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    private function service(): SmsService
    {
        return app(SmsService::class);
    }

    /** What the row holds: given, sent. */
    private function counts(int $userId): array
    {
        $row = app(SmsRepository::class)->counts($userId);

        return [(int) $row->sms_credits, (int) $row->sms_used];
    }

    public function test_a_clinic_is_told_what_it_has_left_and_what_a_package_costs(): void
    {
        $settings = $this->service()->settings(User::factory()->create());

        // What it has left, and the packages from plans.txt — and nothing else:
        // how many it has sent is ours to look at, not its own to read.
        $this->assertSame(['left', 'packages'], array_keys($settings));
        $this->assertSame(0, $settings['left']);
        $this->assertSame([
            ['sms' => 100, 'price_eur' => 8],
            ['sms' => 500, 'price_eur' => 38],
            ['sms' => 1000, 'price_eur' => 72],
        ], $settings['packages']);
    }

    /**
     * «How many are left» is one figure read off the row, for the two readers
     * that ask it: the settings card above, and the navbar's counter
     * (App\Http\Controllers\Api\NavCountController), which wants this and no
     * package list on a timer. Never below zero, whatever the row holds.
     */
    public function test_what_is_left_is_read_off_the_row_for_whoever_asks(): void
    {
        $user = User::factory()->create();
        $sms = $this->service();

        $this->assertSame(0, $sms->leftFor($user));

        $sms->credit($user, $user, 500);
        $this->assertSame(500, $sms->leftFor($user));
        $this->assertSame(500, $sms->settings($user)['left']);

        $sms->spend($user->id, 120);
        // Read off the row and not off the model we handed it, which still
        // says what it said before the sending.
        $this->assertSame(380, $sms->leftFor($user));

        // A row that has somehow sent more than it was given is «none left»
        // and never a negative count.
        DB::table('users')->where('id', $user->id)->update(['sms_credits' => 10, 'sms_used' => 40]);
        $this->assertSame(0, $sms->leftFor($user));
    }

    public function test_messages_are_counted_forward_and_never_past_what_is_left(): void
    {
        $user = User::factory()->create();
        $sms = $this->service();

        $this->assertFalse($sms->spend($user->id));  // nothing to send with
        $this->assertSame([0, 0], $this->counts($user->id));

        $sms->credit($user->fresh(), null, 100);
        $this->assertTrue($sms->spend($user->id));
        $this->assertTrue($sms->spend($user->id, 98));
        $this->assertSame([100, 99], $this->counts($user->id));

        // One left: one of two goes through and the other is refused, because the
        // row's own numbers decide inside the statement. Two messages going out at
        // the same moment can't both take it, and neither can be lost.
        $this->assertTrue($sms->spend($user->id));
        $this->assertFalse($sms->spend($user->id));
        $this->assertSame([100, 100], $this->counts($user->id));

        // Nothing to count, and never backwards: what was sent was sent.
        $this->assertFalse($sms->spend($user->id, 0));
        $this->assertFalse($sms->spend($user->id, -5));
        $this->assertSame([100, 100], $this->counts($user->id));
    }

    /**
     * The other half of counting first: a message the provider then refused
     * is given back, because the clinic pays for the messages that went. It
     * can never give back more than was sent, so a refusal cannot be made
     * into credit.
     */
    public function test_a_message_the_provider_refused_is_given_back(): void
    {
        $user = User::factory()->create();
        $sms = $this->service();
        $sms->credit($user->fresh(), null, 10);

        $this->assertTrue($sms->spend($user->id));
        $this->assertSame([10, 1], $this->counts($user->id));

        $this->assertTrue($sms->giveBack($user->id));
        $this->assertSame([10, 0], $this->counts($user->id));

        // Nothing has been sent now, so there is nothing to give back — and a
        // number that is not one message is no instruction at all.
        $this->assertFalse($sms->giveBack($user->id));
        $this->assertFalse($sms->giveBack($user->id, 0));
        $this->assertFalse($sms->giveBack($user->id, -3));
        $this->assertSame([10, 0], $this->counts($user->id));
    }

    public function test_what_was_sent_is_never_rewritten_by_giving_more_or_taking_some_back(): void
    {
        $user = User::factory()->create();
        $sms = $this->service();

        $this->assertSame(500, $sms->credit($user->fresh(), null, 500));
        $sms->spend($user->id, 120);
        $this->assertSame([500, 120], $this->counts($user->id));

        // More on top: what it has left follows, what it sent stays.
        $this->assertSame(880, $sms->credit($user->fresh(), null, 500));
        $this->assertSame([1000, 120], $this->counts($user->id));

        // Taking some back stops at what it has already sent — that happened.
        $this->assertSame(0, $sms->credit($user->fresh(), null, -5000));
        $this->assertSame([120, 120], $this->counts($user->id));

        // And however much is given, never past the guard against a typo.
        $this->assertSame(SmsService::MAX_CREDITS - 120, $sms->credit($user->fresh(), null, 10 * SmsService::MAX_CREDITS));
        $this->assertSame([SmsService::MAX_CREDITS, 120], $this->counts($user->id));
    }

    public function test_every_change_is_one_line_in_the_accounts_log(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $sms = $this->service();

        $sms->credit($user->fresh(), $admin, 500);          // we gave it some
        $sms->credit($user->fresh(), $user, 100);           // it paid for a package itself
        $sms->credit($user->fresh(), $admin, 0);            // nothing changed: nothing to log

        $rows = DB::table('account_events')->where('user_id', $user->id)->orderBy('id')->get()->all();
        $this->assertCount(2, $rows);
        // How many it had been given, before and after, and who did it.
        $this->assertSame(['sms', '0', '500', $admin->id], [$rows[0]->kind, $rows[0]->from, $rows[0]->to, (int) $rows[0]->by_user_id]);
        $this->assertSame(['sms', '500', '600', $user->id], [$rows[1]->kind, $rows[1]->from, $rows[1]->to, (int) $rows[1]->by_user_id]);
        // A package is paid for once: the line carries the monthly rate as it
        // stands (Basic), which the package doesn't change.
        $this->assertSame([15, 15], [(int) $rows[0]->monthly_rate_eur, (int) $rows[1]->monthly_rate_eur]);
    }

    public function test_only_the_packages_we_sell_can_be_picked(): void
    {
        foreach ([0, 50, 250, 600, 1001, -100, 100.5, 'many', null, true] as $bad) {
            try {
                SmsService::packageSize($bad);
                $this->fail('picked '.var_export($bad, true));
            } catch (RecordException $e) {
                $this->assertSame(422, $e->status);
                $this->assertSame('SMS: one of the packages we sell (100, 500, 1000)', $e->errors[0]);
            }
        }

        // The ones we do sell come back as the plain number they are. Buying one
        // is App\Services\OrderService: it has to be paid for first, and
        // nothing here credits anybody.
        $this->assertSame([100, 500, 1000], array_map(SmsService::packageSize(...), ['100', 500, 1000.0]));
    }

    public function test_the_packages_a_clinic_pays_for_add_up(): void
    {
        $user = User::factory()->create();
        $sms = $this->service();

        $this->assertSame(1000, $sms->credit($user->fresh(), $user, 1000));
        $this->assertSame(1100, $sms->credit($user->fresh(), $user, 100));
        $this->assertSame([1100, 0], $this->counts($user->id));
    }
}
