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
    public function test_organisation_only_supports_plans_of_its_own_family(?string $organisation, ?string $plan, bool $expected): void
    {
        $model = new Organization();
        $model->setRelation('organizationType', (new OrganizationType())->forceFill(['plan_family' => $organisation]));

        $this->assertSame($expected, $model->supportsPlan((new SubscriptionPlan())->forceFill(['plan_family' => $plan])));
    }

    public static function families(): array
    {
        return [
            'same family' => ['builders', 'builders', true],
            'different family' => ['builders', 'property_owner', false],
            'type without a family' => [null, 'builders', true],
            'plan without a family' => ['builders', null, true],
        ];
    }
}
