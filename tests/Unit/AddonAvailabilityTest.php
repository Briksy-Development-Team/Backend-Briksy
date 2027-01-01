<?php

namespace Tests\Unit;

use App\Models\Addon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddonAvailabilityTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_addon_availability_by_plan_family(string $family, string $featureKey, ?array $limits, bool $expected): void
    {
        $addon = new Addon(['feature_key' => $featureKey, 'limits' => $limits]);

        $this->assertSame($expected, $addon->isAvailableForPlanFamily($family));
    }

    #[DataProvider('prices')]
    public function test_price_covers_the_whole_billing_cycle(string $type, ?float $monthly, ?float $yearly, ?float $oneTime, string $cycle, float $expected): void
    {
        $addon = new Addon(['pricing_type' => $type, 'monthly_price' => $monthly, 'yearly_price' => $yearly, 'one_time_price' => $oneTime]);

        $this->assertSame($expected, $addon->priceForBillingCycle($cycle));
    }

    public static function prices(): array
    {
        return [
            'monthly add-on, yearly plan' => ['monthly', 8, 80, null, 'yearly', 80.0],
            'monthly add-on, monthly plan' => ['monthly', 8, 80, null, 'monthly', 8.0],
            'no yearly price, yearly plan' => ['monthly', 8, null, null, 'yearly', 96.0],
            'yearly add-on, monthly plan' => ['yearly', 8, 80, null, 'monthly', 8.0],
            'no monthly price, monthly plan' => ['yearly', null, 120, null, 'monthly', 10.0],
            'one-time, yearly plan' => ['one_time', 5, 50, 20, 'yearly', 20.0],
            'free yearly price stays free' => ['monthly', 8, 0, null, 'yearly', 0.0],
        ];
    }

    public static function cases(): array
    {
        return [
            'trades: no property management' => ['trades_professional', 'property_management', null, false],
            'trades: no extra property capacity' => ['trades_professional', 'custom', ['properties' => 25], false],
            'trades: service management' => ['trades_professional', 'service_management', null, true],
            'trades: extra employees' => ['trades_professional', 'user_management', ['employees' => 5], true],
            'owners: property management' => ['property_owner', 'property_management', ['properties' => 25], true],
            'builders: no service management' => ['builders', 'service_management', null, false],
            'agents: no service management' => ['buyers_agent', 'service_management', null, false],
        ];
    }
}
