<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\NavCountController;
use App\Models\User;
use App\Services\AppointmentRequestService;
use App\Services\ChatService;
use App\Services\HospitalizationService;
use App\Services\SmsService;
use App\Services\StorageService;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class NavCountControllerTest extends TestCase
{
    /** The space summary as StorageService::summary answers it. */
    private const SPACE = ['used' => 1503238553, 'limit' => 5368709120, 'percent' => 27, 'warn' => false, 'full' => false];

    /** @return MockInterface&AppointmentRequestService */
    private function requests(int $waiting): MockInterface
    {
        $requests = Mockery::mock(AppointmentRequestService::class);
        $requests->shouldReceive('waiting')->once()->andReturn($waiting);

        return $requests;
    }

    /** @return MockInterface&HospitalizationService */
    private function ward(int $inWard): MockInterface
    {
        $ward = Mockery::mock(HospitalizationService::class);
        $ward->shouldReceive('inWard')->once()->andReturn($inWard);

        return $ward;
    }

    /**
     * A clinic with people in it, and this reader behind on `$unread` of what
     * they said.
     *
     * @return MockInterface&ChatService
     */
    private function chat(int $unread): MockInterface
    {
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('exists')->once()->andReturn(true);
        $chat->shouldReceive('unread')->once()->andReturn($unread);

        return $chat;
    }

    /** A request with somebody signed in, as the route's middleware leaves it. */
    private function by(?User $user): Request
    {
        $request = Request::create('/api/nav-counts');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function user(bool $owner): User
    {
        $user = new User;
        $user->id = $owner ? 1 : 2;
        $user->clinic_id = $owner ? null : 1; // null is what makes a row the clinic itself

        return $user;
    }

    /**
     * Each figure comes from its own feature's service, under the key the
     * browser draws it by (`core/nav-counts.ts`: `NavCounts.TABLES` for the
     * badges, `space()` and `sms()` for the meters) — so a key renamed on one
     * side is a figure that silently draws nothing on the other.
     */
    public function test_it_names_every_figure_the_navbar_draws(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('summary')->once()->andReturn(self::SPACE);
        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('leftFor')->once()->andReturn(248);
        $chat = $this->chat(unread: 3);

        $response = (new NavCountController)($this->by($this->user(true)), $this->requests(3), $this->ward(7), $storage, $sms, $chat);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'appointment_requests' => 3, 'hospitalizations' => 7,
            'space' => self::SPACE, 'sms' => 248, 'chat' => 3,
        ], $response->getData(true));
    }

    /** Nothing waiting and an empty ward are zeros and not an absent key. */
    public function test_nothing_to_count_is_still_two_numbers(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('summary')->once()->andReturn(self::SPACE);
        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('leftFor')->once()->andReturn(0);

        $answer = (new NavCountController)($this->by($this->user(true)), $this->requests(0), $this->ward(0),
            $storage, $sms, $this->chat(unread: 0))->getData(true);

        $this->assertSame(0, $answer['appointment_requests']);
        $this->assertSame(0, $answer['hospitalizations']);
        $this->assertSame(0, $answer['sms']);
        $this->assertSame(0, $answer['chat']);
    }

    /**
     * A colleague gets the badges and neither meter — and the two services are
     * never asked, which is the half of the rule that costs something: the
     * space is a SUM over this clinic's files, and nobody pays for a figure
     * they are not shown.
     */
    public function test_a_colleague_is_handed_no_meters_and_nothing_is_worked_out_for_them(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldNotReceive('summary');
        $sms = Mockery::mock(SmsService::class);
        $sms->shouldNotReceive('leftFor');

        $this->assertSame([
            'appointment_requests' => 1, 'hospitalizations' => 2,
            'space' => null, 'sms' => null, 'chat' => 4,
        ], (new NavCountController)($this->by($this->user(false)), $this->requests(1), $this->ward(2),
            $storage, $sms, $this->chat(unread: 4))->getData(true));
    }

    /**
     * A practice of one person has no conversation, so the figure is null and
     * no count is worked out — the meters' own rule, applied to the third
     * thing on this route.
     */
    public function test_a_practice_with_nobody_to_talk_to_is_handed_no_chat(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldReceive('summary')->once()->andReturn(self::SPACE);
        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('leftFor')->once()->andReturn(0);
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('exists')->once()->andReturn(false);
        $chat->shouldNotReceive('unread');

        $answer = (new NavCountController)($this->by($this->user(true)), $this->requests(0), $this->ward(0),
            $storage, $sms, $chat)->getData(true);

        $this->assertNull($answer['chat']);
    }

    /** And no signed-in row at all is the same answer rather than an error. */
    public function test_nobody_signed_in_is_handed_no_meters_either(): void
    {
        $storage = Mockery::mock(StorageService::class);
        $storage->shouldNotReceive('summary');
        $sms = Mockery::mock(SmsService::class);
        $sms->shouldNotReceive('leftFor');
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldNotReceive('exists');
        $chat->shouldNotReceive('unread');

        $answer = (new NavCountController)($this->by(null), $this->requests(0), $this->ward(0), $storage, $sms, $chat)->getData(true);

        $this->assertNull($answer['space']);
        $this->assertNull($answer['sms']);
        $this->assertNull($answer['chat']);
    }
}
