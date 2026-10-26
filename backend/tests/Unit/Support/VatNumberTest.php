<?php

namespace Tests\Unit\Support;

use App\Support\VatNumber;
use Tests\TestCase;

class VatNumberTest extends TestCase
{
    public function test_valid_numbers_have_the_right_check_digit(): void
    {
        foreach (['090000045', '094019245'] as $ok) {
            $this->assertTrue(VatNumber::isValid($ok), $ok);
        }
        foreach (['094019246', '123456789', '000000000', '09400924', '0940192450', '09401924A', ''] as $bad) {
            $this->assertFalse(VatNumber::isValid($bad), $bad);
        }
    }

    public function test_complete_appends_the_check_digit(): void
    {
        $this->assertSame('094019245', VatNumber::complete(9401924));
        $this->assertSame(5, VatNumber::checkDigit('09000004'));
        foreach ([1, 10000000, 12345678, 99999999] as $base) {
            $this->assertTrue(VatNumber::isValid(VatNumber::complete($base)), (string) $base);
        }
        $this->assertFalse(VatNumber::isValid(VatNumber::complete(0))); // all zeros is never valid
    }
}
