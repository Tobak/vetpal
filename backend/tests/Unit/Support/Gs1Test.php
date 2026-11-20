<?php

namespace Tests\Unit\Support;

use App\Support\Gs1;
use PHPUnit\Framework\TestCase;

class Gs1Test extends TestCase
{
    /** EAN-13 5012345678900 (check digit right) padded to the 14 digits a DataMatrix carries. */
    private const GTIN = '05012345678900';

    public function test_a_camera_read_with_separators_is_read_exactly(): void
    {
        $this->assertSame(['gtin' => self::GTIN, 'lot' => 'AB12', 'expiry' => '2027-01-31', 'serial' => 'SN99'],
            Gs1::parse('01'.self::GTIN.'10AB12'.Gs1::GS.'17270131'.'21SN99'));
    }

    public function test_a_scanner_that_lost_the_separators_is_split_where_the_rest_reads(): void
    {
        // Lot then serial, both variable, nothing between them.
        $this->assertSame(['gtin' => self::GTIN, 'lot' => 'ABC', 'expiry' => '2028-06-30', 'serial' => 'XYZ'],
            Gs1::parse('01'.self::GTIN.'17280630'.'10ABC'.'21XYZ'));
        // The lot last: it runs to the end.
        $this->assertSame('L-77/B', Gs1::parse('01'.self::GTIN.'21123'.'10L-77/B')['lot'] ?? null);
    }

    public function test_the_bracketed_form_printed_under_a_code(): void
    {
        $this->assertSame(['gtin' => self::GTIN, 'lot' => 'AB12', 'expiry' => '2027-01-31', 'serial' => null],
            Gs1::parse('(01)'.self::GTIN.'(17)270131(10)AB12'));
    }

    public function test_a_symbology_prefix_and_a_day_of_zero(): void
    {
        $this->assertSame('2027-02-28', Gs1::parse(']d2'.'01'.self::GTIN.'17270200')['expiry'] ?? null);
    }

    public function test_a_plain_linear_barcode_is_the_product_alone(): void
    {
        $this->assertSame(['gtin' => self::GTIN, 'lot' => null, 'expiry' => null, 'serial' => null], Gs1::parse('5012345678900'));
    }

    public function test_what_is_not_a_packs_code_reads_as_nothing(): void
    {
        $this->assertNull(Gs1::parse(''));
        $this->assertNull(Gs1::parse('941000024685123'), 'a microchip');
        $this->assertNull(Gs1::parse('5012345678901'), 'a wrong check digit');
        $this->assertNull(Gs1::parse('01'.self::GTIN.'17271301'), 'month 13');
        $this->assertNull(Gs1::parse('10AB12'), 'no product');
        $this->assertNull(Gs1::parse('01'.self::GTIN.'99XYZ'), 'a field no pack carries');
        $this->assertNull(Gs1::parse(str_repeat('1', 151)));
    }

    public function test_check_digits_and_the_forms_a_gtin_is_stored_in(): void
    {
        $this->assertTrue(Gs1::validGtin('96385074'));
        $this->assertTrue(Gs1::validGtin('5012345678900'));
        $this->assertFalse(Gs1::validGtin('501234567891'));
        $this->assertFalse(Gs1::validGtin('5012345678900x'));
        $this->assertSame([self::GTIN, '5012345678900'], Gs1::forms('5012345678900'));
        $this->assertSame(['00000096385074', '0000096385074', '000096385074', '96385074'], Gs1::forms('96385074'));
    }
}
