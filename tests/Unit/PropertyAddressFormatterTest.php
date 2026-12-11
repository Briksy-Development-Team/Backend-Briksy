<?php

namespace Tests\Unit;

use App\Support\Properties\PropertyAddressFormatter;
use PHPUnit\Framework\TestCase;

class PropertyAddressFormatterTest extends TestCase
{
    public function test_formats_standard_australian_address(): void
    {
        $this->assertSame('24 Smith Street, Richmond, VIC 3121', PropertyAddressFormatter::format([
            'address_line_1' => '24 Smith Street', 'suburb' => 'Richmond', 'state' => 'VIC', 'postcode' => '3121',
        ]));
    }

    public function test_formats_unit_and_suite_variations(): void
    {
        $this->assertSame('12/85 Collins Street, Melbourne, VIC 3000', PropertyAddressFormatter::format([
            'address_line_1' => '85 Collins Street', 'address_line_2' => '12', 'suburb' => 'Melbourne', 'state' => 'VIC', 'postcode' => '3000',
        ]));
        $this->assertSame('Suite 5, 120 George Street, Sydney, NSW 2000', PropertyAddressFormatter::format([
            'address_line_1' => '120 George Street', 'address_line_2' => 'Suite 5', 'suburb' => 'Sydney', 'state' => 'NSW', 'postcode' => '2000',
        ]));
    }

    public function test_uses_draft_fallback_without_fabricating_an_address(): void
    {
        $this->assertSame('Untitled Property Draft', PropertyAddressFormatter::format([]));
        $this->assertSame('Legacy title', PropertyAddressFormatter::format([], 'Legacy title'));
    }
}
