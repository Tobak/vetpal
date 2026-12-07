<?php

namespace Tests\Unit\Services;

use App\Services\SmsGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * The one place VetPal speaks to the SMS provider. What matters here is the
 * shape of that conversation: what goes on the wire, and what is read back
 * out of the one line it answers with.
 *
 * Nothing here touches the network — every call is faked, as every test of
 * ours is (and without a username and a password there is no call to make at
 * all, which is how .env.testing leaves it).
 */
class SmsGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.url' => 'https://sms1.greeksms.gr/',
            'sms.username' => 'waters',
            'sms.password' => 'secret',
            'sms.sender' => ['id' => 'VetPal', 'type' => 5],
            'sms.charset' => 'UTF-8',
            'sms.to' => ['number' => null],
        ]);
    }

    private function gateway(): SmsGateway
    {
        return new SmsGateway;
    }

    /** What the body of a faked request came to, as the provider would read it. */
    private function fields(Request $request): array
    {
        $fields = [];
        foreach (explode('&', $request->body()) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[$key] = urldecode($value);
        }

        return $fields;
    }

    public function test_without_credentials_there_is_no_provider_and_no_call(): void
    {
        Http::fake();
        config(['sms.username' => null, 'sms.password' => null]);

        $this->assertFalse($this->gateway()->configured());
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));
        Http::assertNothingSent();

        // Half an account is no account: it would only ever be refused.
        config(['sms.username' => 'waters']);
        $this->assertFalse($this->gateway()->configured());
    }

    /**
     * One POST, the fields the provider's own manual names, and the text in
     * the charset it asks for — the form saying which, or the euro sign never
     * arrives.
     */
    public function test_one_post_carries_the_account_the_sender_the_number_and_the_text(): void
    {
        Http::fake(['sms1.greeksms.gr/*' => Http::response('54062490 UR:waters')]);

        $this->assertTrue($this->gateway()->configured());
        $this->assertTrue($this->gateway()->send('306971234567', 'Vet Athens: ραντεβού για Λούνα'));

        Http::assertSent(function (Request $request) {
            $fields = $this->fields($request);
            $this->assertSame('https://sms1.greeksms.gr/', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame('waters', $fields['username']);
            $this->assertSame('secret', $fields['pass']);
            $this->assertSame('306971234567', $fields['numbers']);
            $this->assertSame('VetPal', $fields['senderid']);
            $this->assertSame('5', $fields['sender_type']);
            // The text is UTF-8 on the wire, and the form says so.
            $this->assertSame('Vet Athens: ραντεβού για Λούνα', $fields['message']);
            $this->assertSame('application/x-www-form-urlencoded; charset=utf-8',
                $request->header('Content-Type')[0]);
            $this->assertStringStartsWith('VetPal/', $request->header('User-Agent')[0]);

            return true;
        });
    }

    /**
     * The charset is a setting because it is the one thing about that
     * interface no answer of its own can tell us: UTF-8 is what it takes
     * today, and a provider that changes its mind is one line in
     * config/sms.php rather than a message of rubbish.
     */
    public function test_another_charset_is_what_goes_on_the_wire_when_one_is_set(): void
    {
        config(['sms.charset' => 'ISO-8859-7']);
        Http::fake(['sms1.greeksms.gr/*' => Http::response('54062490 UR:waters')]);

        $this->assertTrue($this->gateway()->send('306971234567', 'Λούνα'));

        Http::assertSent(function (Request $request) {
            $message = $this->fields($request)['message'];
            $this->assertSame(5, strlen($message)); // one byte a letter, where UTF-8 takes two
            $this->assertSame('Λούνα', mb_convert_encoding($message, 'UTF-8', 'ISO-8859-7'));
            $this->assertSame('application/x-www-form-urlencoded; charset=iso-8859-7',
                $request->header('Content-Type')[0]);

            return true;
        });
    }

    /**
     * «Error:<number>» is a refusal, whatever the number — the provider's own
     * numbering has drifted since its manual, so an unknown one is still a no
     * and never a message counted as sent.
     */
    public function test_a_numbered_error_is_a_refusal_and_the_reason_goes_to_the_log(): void
    {
        /** @var MockInterface&LoggerInterface $log */
        $log = Mockery::spy(LoggerInterface::class);
        Log::swap($log);

        Http::fake(['sms1.greeksms.gr/*' => Http::response('Error:1')]);
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));
        $log->shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $said, array $about) => $about['code'] === 1
                && str_contains((string) $about['reason'], 'password'));

        Http::fake(['sms1.greeksms.gr/*' => Http::response('Error:77')]);
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));

        // And so is an answer that says nothing at all.
        Http::fake(['sms1.greeksms.gr/*' => Http::response('')]);
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));
    }

    /** A provider that cannot be reached is a refusal too, not an error thrown at the clinic. */
    public function test_a_provider_that_cannot_be_reached_is_a_refusal(): void
    {
        Http::fake(['sms1.greeksms.gr/*' => Http::response('nope', 500)]);
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));

        Http::fake(fn () => throw new \RuntimeException('no route to host'));
        $this->assertFalse($this->gateway()->send('306971234567', 'Vet: ραντεβού'));
    }

    /** Nothing to send it to, or nothing to send: no call at all. */
    public function test_an_empty_number_or_an_empty_text_is_not_sent(): void
    {
        Http::fake();
        $this->assertFalse($this->gateway()->send('', 'Vet: ραντεβού'));
        $this->assertFalse($this->gateway()->send('306971234567', ''));
        Http::assertNothingSent();
    }

    /**
     * While this is being developed every message goes to one mobile instead
     * of the owner's, with the number it was really for in front of the text
     * — the SMS half of mail.to.address — and the whole thing is still cut to
     * one message, since that prefix is paid for like any other characters.
     */
    public function test_one_mobile_takes_every_message_while_that_is_set(): void
    {
        // Written for the provider as an owner's own is: the country code is put
        // back on, so a bare 697… in an .env is not refused where a record's is not.
        config(['sms.to.number' => '6970000000']);
        Http::fake(['sms1.greeksms.gr/*' => Http::response('54062490 UR:waters')]);

        $this->assertTrue($this->gateway()->send('306971234567', str_repeat('ab ', 60)));

        Http::assertSent(function (Request $request) {
            $fields = $this->fields($request);
            $this->assertSame('306970000000', $fields['numbers']);
            $this->assertStringStartsWith('[306971234567] ', $fields['message']);
            $this->assertLessThanOrEqual(160, mb_strlen($fields['message']));

            return true;
        });
    }

    /** Our balance (§7): the credits address with the account, and the bare number it answers. */
    public function test_the_balance_is_the_number_the_credits_address_answers(): void
    {
        Http::fake(['sms1.greeksms.gr/credits/index.php' => Http::response("693.6\n")]);

        $this->assertSame(693.6, $this->gateway()->credits());

        Http::assertSent(function (Request $request) {
            $this->assertSame('https://sms1.greeksms.gr/credits/index.php', $request->url());
            $this->assertSame(['username' => 'waters', 'pass' => 'secret'], $this->fields($request));

            return true;
        });
    }

    /** A figure we do not have is not a zero: no provider, a refusal, an outage — all null. */
    public function test_no_balance_is_null_and_never_zero(): void
    {
        // One sequence, since a later Http::fake() is only asked after an earlier one.
        Http::fake(['*' => Http::sequence()
            ->push('Error:1')
            ->push('Forbidden', 403)
            ->pushResponse(fn () => throw new \RuntimeException('no route to host'))]);

        config(['sms.username' => null]);
        $this->assertNull($this->gateway()->credits());
        Http::assertNothingSent();

        config(['sms.username' => 'waters']);
        $this->assertNull($this->gateway()->credits()); // Error:1, the account refused
        $this->assertNull($this->gateway()->credits()); // a 403
        $this->assertNull($this->gateway()->credits()); // nobody there
        Http::assertSequencesAreEmpty(); // all three asked for
    }
}
