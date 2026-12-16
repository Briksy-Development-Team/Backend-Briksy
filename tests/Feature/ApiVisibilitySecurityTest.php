<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\MarketingReel;
use App\Models\Media;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PropertyListing;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiVisibilitySecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_property_cannot_be_favorited(): void
    {
        [$seeker, $organization, $owner] = $this->actors();
        $property = PropertyListing::query()->create([
            'org_id' => $organization->id,
            'creator_id' => $owner->id,
            'title' => 'Private listing',
            'status' => 'Draft',
        ]);
        Sanctum::actingAs($seeker, ['seeker']);

        $this->postJson('/api/seeker/favorites', [
            'type' => 'property',
            'target_id' => $property->id,
        ])->assertNotFound();
    }

    public function test_collection_items_are_removed_from_public_payload_after_property_is_private(): void
    {
        [$seeker, $organization, $owner] = $this->actors();
        $property = PropertyListing::query()->create([
            'org_id' => $organization->id,
            'creator_id' => $owner->id,
            'title' => 'Formerly public listing',
            'status' => 'Published',
        ]);
        $collection = Collection::query()->create(['user_id' => $seeker->id, 'name' => 'Saved', 'is_default' => false]);
        CollectionItem::query()->create([
            'collection_id' => $collection->id,
            'collectable_type' => PropertyListing::class,
            'collectable_id' => $property->id,
        ]);
        $property->update(['status' => 'Draft']);
        Sanctum::actingAs($seeker, ['seeker']);

        $this->getJson("/api/seeker/collections/{$collection->id}/items")
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 0)
            ->assertJsonMissing(['title' => 'Formerly public listing']);
    }

    public function test_private_reel_thumbnail_is_not_publicly_served(): void
    {
        Storage::fake('public');
        [, $organization, $owner] = $this->actors();
        $property = PropertyListing::query()->create([
            'org_id' => $organization->id,
            'creator_id' => $owner->id,
            'title' => 'Private listing',
            'status' => 'Draft',
        ]);
        Storage::disk('public')->put('private-reel.jpg', 'private');
        $reel = MarketingReel::query()->create([
            'organization_id' => $organization->id,
            'model_type' => PropertyListing::class,
            'model_id' => $property->id,
            'file_url' => 'storage/private-reel.mp4',
            'thumbnail_url' => 'storage/private-reel.jpg',
        ]);

        $this->get("/api/marketing-reels/{$reel->id}/thumbnail")->assertNotFound();
    }

    /** @return array{0: User, 1: Organization, 2: User} */
    private function actors(): array
    {
        $type = OrganizationType::query()->create([
            'name' => 'Company',
            'slug' => 'company-' . uniqid(),
            'is_active' => true,
        ]);
        $organization = Organization::query()->create([
            'type_id' => $type->id,
            'name' => 'Tenant',
            'slug' => 'tenant-' . uniqid(),
            'is_verified' => true,
        ]);
        $owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-' . uniqid() . '@example.com',
            'password_hash' => 'password123',
            'organization_id' => $organization->id,
        ]);
        $seeker = User::query()->create([
            'name' => 'Seeker',
            'email' => 'seeker-' . uniqid() . '@example.com',
            'password_hash' => 'password123',
        ]);
        $role = Role::query()->firstOrCreate(['name' => 'seeker'], ['scope' => 'global', 'is_system' => true]);
        $seeker->roles()->attach($role->id, ['id' => (string) \Illuminate\Support\Str::uuid()]);

        return [$seeker, $organization, $owner];
    }
}
