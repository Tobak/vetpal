<?php

namespace Tests\Unit\Http\Controllers\Api;

use App\Http\Controllers\Api\NavCountController;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\AppointmentRequestService;
use App\Services\ChatService;
use App\Services\HospitalizationService;
use App\Services\NotifyService;
use App\Services\ProductOrderService;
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

    /**
     * How often this practice has told an owner anything [333] — the one
     * figure on this route that the navbar draws **nothing** from: the pages
     * carrying a «Send» button watch it and re-read themselves when it moves,
     * so it is here to be carried and not to be shown.
     *
     * @return MockInterface&NotifyService
     */
    private function notify(int $told): MockInterface
    {
        $notify = Mockery::mock(NotifyService::class);
        $notify->shouldReceive('told')->once()->andReturn($told);

        return $notify;
    }

    /**
     * What the **others** in the practice did that this reader has not seen
     * [342], in a practice that has others.
     *
     * @return MockInterface&ActivityService
     */
    private function activity(int $unseen): MockInterface
    {
        $activity = Mockery::mock(ActivityService::class);
        $activity->shouldReceive('exists')->once()->andReturn(true);
        $activity->shouldReceive('unseen')->once()->andReturn($unseen);

        return $activity;
    }

    /**
     * The orders from the portal nobody has answered.
     *
     * @return MockInterface&ProductOrderService
     */
    private function orders(int $waiting): MockInterface
    {
        $orders = Mockery::mock(ProductOrderService::class);
        $orders->shouldReceive('waiting')->once()->andReturn($waiting);

        return $orders;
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

        $response = (new NavCountController)($this->by($this->user(true)), $this->requests(3), $this->ward(7),
            $storage, $sms, $chat, $this->notify(12), $this->activity(5), $this->orders(4));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'appointment_requests' => 3, 'product_orders' => 4, 'hospitalizations' => 7,
            'space' => self::SPACE, 'sms' => 248, 'chat' => 3, 'told' => 12, 'activity' => 5,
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
            $storage, $sms, $this->chat(unread: 0), $this->notify(0), $this->activity(0), $this->orders(0))->getData(true);

        $this->assertSame(0, $answer['appointment_requests']);
        $this->assertSame(0, $answer['hospitalizations']);
        $this->assertSame(0, $answer['sms']);
        $this->assertSame(0, $answer['chat']);
        // A practice that has told nobody anything yet is a 0 here as well,
        // and not an absent key: the watch compares it with the figure before.
        $this->assertSame(0, $answer['told']);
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
            'appointment_requests' => 1, 'product_orders' => 0, 'hospitalizations' => 2,
            // Told is **not** a meter: it is the practice's news, so everybody
            // working there reads it [333].
            'space' => null, 'sms' => null, 'chat' => 4, 'told' => 9, 'activity' => 2,
        ], (new NavCountController)($this->by($this->user(false)), $this->requests(1), $this->ward(2),
            $storage, $sms, $this->chat(unread: 4), $this->notify(9), $this->activity(2), $this->orders(0))->getData(true));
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

        // Nobody to talk to is also nobody else's act to count [342].
        $activity = Mockery::mock(ActivityService::class);
        $activity->shouldReceive('exists')->once()->andReturn(false);
        $activity->shouldNotReceive('unseen');

        $answer = (new NavCountController)($this->by($this->user(true)), $this->requests(0), $this->ward(0),
            $storage, $sms, $chat, $this->notify(0), $activity, $this->orders(0))->getData(true);

        $this->assertNull($answer['chat']);
        $this->assertNull($answer['activity']);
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
        // Nobody to have a clinic, so nothing is asked of that one either.
        $notify = Mockery::mock(NotifyService::class);
        $notify->shouldNotReceive('told');
        $activity = Mockery::mock(ActivityService::class);
        $activity->shouldNotReceive('exists');
        $activity->shouldNotReceive('unseen');

        $answer = (new NavCountController)($this->by(null), $this->requests(0), $this->ward(0),
            $storage, $sms, $chat, $notify, $activity, $this->orders(0))->getData(true);

        $this->assertNull($answer['space']);
        $this->assertNull($answer['sms']);
        $this->assertNull($answer['chat']);
        $this->assertNull($answer['told']);
        $this->assertNull($answer['activity']);
    }
}
