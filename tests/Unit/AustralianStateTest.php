<?php

namespace Tests\Unit;

use App\Rules\AustralianState;
use PHPUnit\Framework\TestCase;

class AustralianStateTest extends TestCase
{
    public function test_normalizes_codes_and_full_names(): void
    {
        foreach (AustralianState::OPTIONS as $code) {
            $this->assertSame($code, AustralianState::normalize(strtolower($code)));
        }

        $this->assertSame('NSW', AustralianState::normalize('New South Wales'));
        $this->assertSame('ACT', AustralianState::normalize('Australian Capital Territory'));
        $this->assertNull(AustralianState::normalize(''));
    }

    public function test_unknown_values_are_not_silently_converted(): void
    {
        $this->assertSame('CALIFORNIA', AustralianState::normalize('California'));
    }
}
