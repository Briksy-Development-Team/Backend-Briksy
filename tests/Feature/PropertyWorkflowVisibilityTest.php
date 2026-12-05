<?php

namespace Tests\Feature;

use App\Models\PropertyListing;
use App\Models\User;
use App\Support\Properties\PropertyWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PropertyWorkflowVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_property_remains_public_after_normal_admin_edit(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'harborview-realty@brisky.example')->firstOrFail();
        $property = PropertyListing::query()
            ->where('org_id', $admin->organization_id)
            ->where('status', PropertyWorkflow::STATUS_PUBLISHED)
            ->firstOrFail();
        $newPrice = 987654.32;

        $this->getJson('/api/seeker/properties/' . $property->generated_id)
            ->assertOk()
            ->assertJsonPath('data.status', PropertyWorkflow::STATUS_PUBLISHED);

        Sanctum::actingAs($admin, ['admin']);
        $this->putJson('/api/admin/properties/' . $property->generated_id, [
            'price' => $newPrice,
        ])->assertOk();

        $property->refresh();
        $this->assertSame(PropertyWorkflow::STATUS_PUBLISHED, $property->status);
        $this->assertNotNull($property->published_at);

        $this->getJson('/api/seeker/properties/' . $property->generated_id)
            ->assertOk()
            ->assertJsonPath('data.price', $newPrice);
    }

    public function test_published_property_requires_review_after_address_edit(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'harborview-realty@brisky.example')->firstOrFail();
        $property = PropertyListing::query()
            ->where('org_id', $admin->organization_id)
            ->where('status', PropertyWorkflow::STATUS_PUBLISHED)
            ->firstOrFail();

        Sanctum::actingAs($admin, ['admin']);
        $this->putJson('/api/admin/properties/' . $property->generated_id, [
            'address' => '99 Review Street',
        ])->assertOk();

        $property->refresh();
        $this->assertSame(PropertyWorkflow::STATUS_PENDING_REVIEW, $property->status);
        $this->assertNotNull($property->published_at);

        $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertNotFound();
    }

    public function test_pending_verified_property_is_published_when_approved(): void
    {
        $this->seed();

        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();
        $property = PropertyListing::query()
            ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW)
            ->firstOrFail();

        $property->forceFill([
            'location_verified' => true,
            'published_at' => null,
        ])->save();

        Sanctum::actingAs($superAdmin, ['super_admin']);
        $this->patchJson('/api/super-admin/properties/' . $property->generated_id . '/approve')
            ->assertOk()
            ->assertJsonPath('data.status', PropertyWorkflow::STATUS_PUBLISHED);

        $property->refresh();
        $this->assertSame(PropertyWorkflow::STATUS_PUBLISHED, $property->status);
        $this->assertNotNull($property->published_at);

        $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertOk();
    }

    public function test_approved_property_remains_public_before_location_verification_and_publishes_when_verified(): void
    {
        $this->seed();

        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();
        $property = PropertyListing::query()
            ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW)
            ->firstOrFail();

        $property->forceFill([
            'status' => PropertyWorkflow::STATUS_APPROVED,
            'location_verified' => false,
            'published_at' => null,
        ])->save();

        $this->getJson('/api/seeker/properties/' . $property->generated_id)
            ->assertOk()
            ->assertJsonPath('data.status', PropertyWorkflow::STATUS_APPROVED);

        Sanctum::actingAs($superAdmin, ['super_admin']);
        $this->patchJson('/api/super-admin/properties/' . $property->generated_id . '/verify-location')
            ->assertOk()
            ->assertJsonPath('data.status', PropertyWorkflow::STATUS_PUBLISHED);

        $property->refresh();
        $this->assertSame(PropertyWorkflow::STATUS_PUBLISHED, $property->status);
        $this->assertTrue((bool) $property->location_verified);
        $this->assertNotNull($property->published_at);

        $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertOk();
    }

    public function test_non_public_statuses_are_hidden_from_public_detail_search_and_builder_properties(): void
    {
        $this->seed();

        $property = PropertyListing::query()
            ->where('status', PropertyWorkflow::STATUS_PUBLISHED)
            ->firstOrFail();
        $organization = $property->organization;
        $publicStatuses = [PropertyWorkflow::STATUS_APPROVED, PropertyWorkflow::STATUS_PUBLISHED];
        $hiddenStatuses = [
            PropertyWorkflow::STATUS_DRAFT,
            PropertyWorkflow::STATUS_PENDING_REVIEW,
            PropertyWorkflow::STATUS_REJECTED,
            PropertyWorkflow::STATUS_ARCHIVED,
        ];

        foreach ($publicStatuses as $status) {
            $property->forceFill(['status' => $status])->save();
            $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertOk();
        }

        foreach ($hiddenStatuses as $status) {
            $property->forceFill(['status' => $status])->save();

            $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertNotFound();
            $this->getJson('/api/seeker/properties?organization_slug=' . $organization->slug)
                ->assertOk()
                ->assertJsonMissing(['id' => $property->id]);
        }

        $property->delete();
        $this->getJson('/api/seeker/properties/' . $property->generated_id)->assertNotFound();
    }
}
