<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SubscriptionPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrganizationPlanSupportTest extends TestCase
{
    #[DataProvider('families')]
    public function test_organisation_only_supports_plans_of_its_own_family(?string $organisation, ?string $plan, bool $expected, ?string $slug = null): void
    {
        $model = new Organization();
        $model->setRelation('organizationType', (new OrganizationType())->forceFill(['plan_family' => $organisation, 'slug' => $slug]));

        $this->assertSame($expected, $model->supportsPlan((new SubscriptionPlan())->forceFill(['plan_family' => $plan])));
    }

    public static function families(): array
    {
        return [
            'same family' => ['builders', 'builders', true],
            'different family' => ['builders', 'property_owner', false],
            'type without a family' => [null, 'builders', true],
            'builder type without a saved family, trades plan' => [null, 'trades_professional', false, 'builders'],
            'builder type without a saved family, builder plan' => [null, 'builders', true, 'builders'],
            'real estate type without a saved family, builder plan' => [null, 'builders', false, 'real-estate'],
            'real estate type without a saved family, property plan' => [null, 'property_owner', true, 'real-estate'],
            'trades type without a saved family, property plan' => [null, 'property_owner', false, 'trades-professionals'],
            'plan without a family' => ['builders', null, true],
        ];
    }
}
