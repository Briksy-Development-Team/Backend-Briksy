<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Models\SubscriptionPlan;
use Tests\TestCase;

class SubscriptionPlanVisibilityTest extends TestCase
{
    private function plan(array $attributes = []): SubscriptionPlan
    {
        return (new SubscriptionPlan())->forceFill(['id' => 'plan-a', 'is_active' => true, 'is_private' => false, ...$attributes]);
    }

    public function test_private_plan_is_only_visible_to_the_organisation_on_it(): void
    {
        $private = $this->plan(['is_private' => true]);

        $this->assertFalse($private->isVisibleTo(null));
        $this->assertFalse($private->isVisibleTo((new Organization())->forceFill(['plan_id' => 'plan-b'])));
        $this->assertTrue($private->isVisibleTo((new Organization())->forceFill(['plan_id' => 'plan-a'])));
        $this->assertTrue($this->plan()->isVisibleTo(null));
        $this->assertFalse($this->plan(['is_active' => false])->isVisibleTo(null));
    }

    public function test_price_is_hidden_for_contact_us_plans(): void
    {
        $this->assertTrue($this->plan(['show_price' => false])->hidesPrice());
        $this->assertTrue($this->plan(['show_price' => true, 'billing_enabled' => false])->hidesPrice());
        $this->assertFalse($this->plan(['show_price' => true, 'billing_enabled' => true])->hidesPrice());
    }
}
