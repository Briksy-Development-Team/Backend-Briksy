<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\PublicMediaEntitlementService;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BuilderSubscriptionEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_builder_limits_are_resolved_independently(): void
    {
        $user = $this->builderUser([
            ['name' => 'Home Designs', 'enabled' => true, 'value' => 2],
            ['name' => 'Properties', 'enabled' => true, 'value' => 4],
            ['name' => 'Projects', 'enabled' => true, 'value' => 3],
            ['name' => 'Images', 'enabled' => true, 'value' => 8],
            ['name' => 'Videos', 'enabled' => true, 'value' => 2],
        ]);

        $resolved = app(PlanCapabilityResolver::class)->resolved($user);

        $this->assertSame(2, $resolved['limits']['home_designs']);
        $this->assertSame(4, $resolved['limits']['property_listings']);
        $this->assertSame(3, $resolved['limits']['projects']);
        $this->assertSame(8, $resolved['limits']['images']);
        $this->assertSame(2, $resolved['limits']['videos']);
    }

    public function test_explicitly_disabled_builder_catalogue_features_have_zero_capacity(): void
    {
        $user = $this->builderUser([
            ['name' => 'Home Designs', 'enabled' => false, 'value' => 0],
            ['name' => 'Projects', 'enabled' => false, 'value' => 0],
        ]);

        $resolved = app(PlanCapabilityResolver::class)->resolved($user);

        $this->assertSame(0, $resolved['limits']['home_designs']);
        $this->assertSame(0, $resolved['limits']['projects']);
        $this->assertFalse($resolved['features']['home_designs']['enabled']);
        $this->assertFalse($resolved['features']['projects']['enabled']);
    }

    public function test_home_design_media_uses_its_own_plan_features(): void
    {
        $organization = $this->builderUser([
            ['name' => 'Home Design Images', 'enabled' => true, 'value' => 3],
            ['name' => 'Home Design Videos', 'enabled' => true, 'value' => 1],
        ])->organization;

        $media = app(PublicMediaEntitlementService::class);

        $this->assertSame(3, $media->limitFor($organization, 'home_design', 'image'));
        $this->assertSame(1, $media->limitFor($organization, 'home_design', 'video'));
    }

    private function builderUser(array $features): User
    {
        $type = OrganizationType::create([
            'name' => 'Builders',
            'slug' => 'builders',
            'plan_family' => 'builders',
        ]);
        $plan = SubscriptionPlan::create([
            'name' => 'Builder entitlement test',
            'plan_family' => 'builders',
            'stripe_price_id' => 'builder-entitlement-test-'.uniqid(),
            'staff_seat_limit' => 2,
            'features' => $features,
            'is_active' => true,
        ]);
        $organization = Organization::create([
            'name' => 'Builder entitlement test organization',
            'slug' => 'builder-entitlement-'.uniqid(),
            'type_id' => $type->id,
            'plan_id' => $plan->id,
        ]);
        Subscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $plan->id,
            'stripe_subscription_id' => 'sub-builder-'.uniqid(),
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addDay(),
        ]);

        return User::create([
            'name' => 'Builder admin',
            'email' => 'builder-'.uniqid().'@example.test',
            'password_hash' => Hash::make('password'),
            'organization_id' => $organization->id,
        ])->load('organization.currentSubscription.plan');
    }
}
