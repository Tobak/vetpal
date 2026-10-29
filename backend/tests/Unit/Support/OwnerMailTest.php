<?php

namespace Tests\Unit\Support;

use App\Support\OwnerMail;
use Tests\TestCase;

/**
 * The two things every message to an owner settles the same way: the language
 * it is written in, and the «[address] » in front of the subject while all of
 * them go to one address.
 */
class OwnerMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.locale' => null, 'mail.to.address' => null]);
        app()->setLocale('en');
    }

    public function test_an_owner_is_written_to_in_their_clinic_s_language(): void
    {
        $this->assertSame('el', OwnerMail::language('el'));
        $this->assertSame('it', OwnerMail::language('it'));
    }

    /** No language of its own, or not one of ours: the language of the request. */
    public function test_a_clinic_without_a_language_of_its_own_falls_back_to_the_request(): void
    {
        app()->setLocale('es');
        foreach ([null, '', 'fr', '../../etc', 42] as $nothing) {
            $this->assertSame('es', OwnerMail::language($nothing), var_export($nothing, true));
        }
    }

    /** While it is being developed, one language whatever the clinic reads. */
    public function test_mail_locale_writes_every_message_in_that_language(): void
    {
        config(['mail.locale' => 'el']);
        $this->assertSame('el', OwnerMail::language('it'));
        $this->assertSame('el', OwnerMail::language(null));

        // Not one of ours: ignored, as elsewhere.
        config(['mail.locale' => 'fr']);
        $this->assertSame('it', OwnerMail::language('it'));
    }

    public function test_nothing_is_put_in_front_of_a_subject_once_the_owners_are_written_to(): void
    {
        $this->assertSame('', OwnerMail::intendedFor('maria@example.com'));
    }

    /** Everything to one address: the subject says which it was really for. */
    public function test_the_address_it_was_for_goes_in_front_while_all_of_them_go_to_one(): void
    {
        config(['mail.to.address' => 'admin@vetpal.net']);
        $this->assertSame('[maria@example.com] ', OwnerMail::intendedFor('maria@example.com'));
        $this->assertSame('[maria@example.com] ', OwnerMail::intendedFor('  maria@example.com '));

        // Nothing to say it was for: nothing in front of it.
        foreach ([null, '', '   ', 7] as $nothing) {
            $this->assertSame('', OwnerMail::intendedFor($nothing), var_export($nothing, true));
        }
    }
}
