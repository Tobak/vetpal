<?php

namespace Tests\Unit\Services;

use App\Repositories\SettingRepository;
use App\Services\DeliveryService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Whether and where messages go [354], with no database: what nothing chosen
 * means, what each choice overrides, and the one case that must send nothing.
 */
class DeliveryServiceTest extends TestCase
{
    /** @var MockInterface&SettingRepository */
    private MockInterface $settings;

    /** @param  array<string, string>  $stored */
    private function service(array $stored = []): DeliveryService
    {
        $this->settings = Mockery::mock(SettingRepository::class);
        $this->settings->shouldReceive('get')->andReturnUsing(fn (string $key) => $stored[$key] ?? null);

        return new DeliveryService($this->settings);
    }

    /** Nothing chosen is how it behaved before there was a switch: on, and «test» only while .env names a destination. */
    public function test_nothing_chosen_is_todays_behaviour(): void
    {
        config(['mail.test_to.address' => null, 'sms.to.number' => null]);
        $plain = $this->service();
        $this->assertTrue($plain->on('email'));
        $this->assertSame('real', $plain->target('email'));
        $this->assertNull($plain->redirect('email'));
        $this->assertFalse($plain->blocked('sms'));

        config(['mail.test_to.address' => 'admin@vetpal.net', 'sms.to.number' => '6971234567']);
        $withTest = $this->service();
        $this->assertSame('test', $withTest->target('email'));
        $this->assertSame('admin@vetpal.net', $withTest->redirect('email'));
        // Written for the provider as an owner's mobile is, with its country code.
        $this->assertSame('306971234567', $withTest->redirect('sms'));
    }

    /** «real» chosen sends to the owners even while .env names a test destination. */
    public function test_real_overrides_the_test_destination(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $service = $this->service(['email_to' => 'real']);

        $this->assertNull($service->redirect('email'));
        $this->assertFalse($service->blocked('email'));
    }

    /** «test» chosen with nowhere to send it sends nothing — never the owner instead. */
    public function test_test_with_no_destination_sends_nothing(): void
    {
        config(['sms.to.number' => '']);
        $service = $this->service(['sms_to' => 'test']);

        $this->assertTrue($service->blocked('sms'));
        $this->assertNull($service->redirect('sms'));
    }

    /** Off is off, whatever the destination. */
    public function test_off_sends_nothing(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $service = $this->service(['email_on' => '0']);

        $this->assertFalse($service->on('email'));
        $this->assertTrue($service->blocked('email'));
        $this->assertFalse($service->blocked('sms'));
    }

    /** Only what is given is written. */
    public function test_setting_writes_only_what_is_given(): void
    {
        $service = $this->service();
        $this->settings->shouldReceive('set')->once()->with('sms_on', '0');
        $this->settings->shouldReceive('set')->once()->with('email_to', 'real');

        $service->set('sms', on: false);
        $service->set('email', to: 'real');
        $this->addToAssertionCount(1);
    }
}
