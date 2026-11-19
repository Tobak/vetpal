<?php

namespace Tests\Unit\Support;

use App\Support\OutgoingMail;
use Tests\TestCase;

/**
 * The two things every message VetPal sends settles the same way, to an
 * owner or to a colleague being invited: the language it is written in, and
 * the «[address] » in front of the subject while all of them go to one
 * address.
 */
class OutgoingMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.locale' => null, 'mail.test_to.address' => null]);
        app()->setLocale('en');
    }

    public function test_an_owner_is_written_to_in_their_clinic_s_language(): void
    {
        $this->assertSame('el', OutgoingMail::language('el'));
        $this->assertSame('it', OutgoingMail::language('it'));
    }

    /** No language of its own, or not one of ours: the language of the request. */
    public function test_a_clinic_without_a_language_of_its_own_falls_back_to_the_request(): void
    {
        app()->setLocale('es');
        foreach ([null, '', 'fr', '../../etc', 42] as $nothing) {
            $this->assertSame('es', OutgoingMail::language($nothing), var_export($nothing, true));
        }
    }

    /** While it is being developed, one language whatever the clinic reads. */
    public function test_mail_locale_writes_every_message_in_that_language(): void
    {
        config(['mail.locale' => 'el']);
        $this->assertSame('el', OutgoingMail::language('it'));
        $this->assertSame('el', OutgoingMail::language(null));

        // Not one of ours: ignored, as elsewhere.
        config(['mail.locale' => 'fr']);
        $this->assertSame('it', OutgoingMail::language('it'));
    }

    public function test_nothing_is_put_in_front_of_a_subject_once_the_owners_are_written_to(): void
    {
        $this->assertSame('', OutgoingMail::intendedFor('maria@example.com'));
    }

    /** Everything to one address: the subject says which it was really for. */
    public function test_the_address_it_was_for_goes_in_front_while_all_of_them_go_to_one(): void
    {
        config(['mail.test_to.address' => 'admin@vetpal.net']);
        $this->assertSame('[maria@example.com] ', OutgoingMail::intendedFor('maria@example.com'));
        $this->assertSame('[maria@example.com] ', OutgoingMail::intendedFor('  maria@example.com '));

        // Nothing to say it was for: nothing in front of it.
        foreach ([null, '', '   ', 7] as $nothing) {
            $this->assertSame('', OutgoingMail::intendedFor($nothing), var_export($nothing, true));
        }
    }
}
