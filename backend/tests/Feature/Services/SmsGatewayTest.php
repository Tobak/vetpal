<?php

namespace Tests\Feature\Services;

use App\Services\SmsGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The gateway as the application really builds it: against config/sms.php
 * itself rather than against values a test set.
 */
class SmsGatewayTest extends TestCase
{
    /**
     * There is no provider in the tests, and that is what keeps them off the
     * network: nothing in .env.testing configures one, so every SMS of the
     * suite is counted and marked and nothing is ever posted anywhere.
     */
    public function test_the_tests_have_no_provider(): void
    {
        Http::fake();

        $this->assertFalse(app(SmsGateway::class)->configured());
        $this->assertFalse(app(SmsGateway::class)->send('306971234567', 'Vet: ραντεβού'));
        Http::assertNothingSent();
    }

    /**
     * What the shipped settings say: the provider's address, the sender field
     * VetPal registered with it, and no mobile standing in for the owners'
     * (which an .env fills in while this is being developed).
     */
    public function test_the_shipped_settings_name_the_provider_and_the_sender(): void
    {
        $this->assertSame('https://sms1.greeksms.gr/', config('sms.url'));
        $this->assertSame('VetPal', config('sms.sender.id'));
        $this->assertSame(5, (int) config('sms.sender.type'));
        // UTF-8, although the provider's manual asks for iso-8859-7: that is
        // measured against the live interface, which refuses the other outright.
        $this->assertSame('UTF-8', config('sms.charset'));
        $this->assertLessThanOrEqual(11, mb_strlen((string) config('sms.sender.id')));
        $this->assertSame(1, preg_match('/^[A-Za-z0-9.,\-=!;?_]+$/', (string) config('sms.sender.id')),
            'the provider carries no other character in a sender field');
    }

    /** Given an account, the call is made with what that account holds. */
    public function test_with_an_account_it_posts_to_the_address_in_the_settings(): void
    {
        config(['sms.username' => 'waters', 'sms.password' => 'secret']);
        Http::fake(['sms1.greeksms.gr/*' => Http::response('54062490 UR:waters')]);

        $this->assertTrue(app(SmsGateway::class)->send('306971234567', 'Vet Athens: ραντεβού'));

        Http::assertSent(fn (Request $request) => $request->url() === config('sms.url')
            && str_contains($request->body(), 'username=waters'));
    }
}
