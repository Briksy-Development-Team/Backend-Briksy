<?php

namespace Tests\Support;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Str;

trait CreatesBusinessUsers
{
    /** An organisation owner with an active plan and every permission. */
    protected function businessOwner(string $family, array $features, array $plan = []): User
    {
        $type = OrganizationType::query()->firstOrCreate(
            ['slug' => $family === 'buyers_agent' ? 'buyers-agent' : $family],
            ['name' => Str::headline($family), 'plan_family' => $family, 'is_active' => true, ...($family === 'builders' ? ['capability_profile' => 'builder'] : [])],
        );
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Test plan', 'slug' => 'plan-'.Str::random(8), 'plan_family' => $family, 'stripe_price_id' => 'price_'.Str::random(8),
            'staff_seat_limit' => 5, 'is_active' => true,
            'features' => array_map(fn (string $name): array => ['name' => $name, 'enabled' => true, 'value' => 20], $features),
            ...$plan,
        ]);
        $organization = Organization::query()->create([
            'name' => 'Test '.$family, 'slug' => 'test-'.Str::random(8), 'type_id' => $type->id, 'plan_id' => $plan->id, 'contact_email' => 'org-'.Str::random(6).'@example.test',
        ]);
        Subscription::query()->create([
            'organization_id' => $organization->id, 'subscription_plan_id' => $plan->id, 'stripe_subscription_id' => 'sub_'.Str::random(8),
            'status' => 'active', 'current_period_start' => now()->subDay(), 'current_period_end' => now()->addMonth(),
        ]);
        $user = User::query()->create([
            'name' => 'Owner', 'email' => 'owner-'.Str::lower(Str::random(6)).'@example.test', 'password_hash' => 'Correct1!', 'organization_id' => $organization->id,
        ]);
        $role = Role::query()->firstOrCreate(['name' => 'admin'], ['scope' => 'global', 'is_system' => true]);
        foreach (['project.view', 'project.create', 'project.update', 'company.view', 'company.update', 'settings.update', 'user.view', 'user.create', 'user.update', 'service.view', 'service.create', 'service.update', 'inquiry.view', 'inquiry.update', 'billing.view'] as $permission) {
            Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission, 'module' => Str::before($permission, '.'), 'action' => Str::after($permission, '.')]);
        }
        $role->permissions()->syncWithoutDetaching(Permission::query()->pluck('id')->mapWithKeys(fn ($id): array => [$id => ['id' => (string) Str::uuid()]]));
        $user->roles()->attach($role->id, ['id' => (string) Str::uuid(), 'organization_id' => $organization->id]);

        return $user->fresh();
    }
}
