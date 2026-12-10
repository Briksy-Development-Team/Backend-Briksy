<?php

namespace Tests\Feature;

use App\Models\MarketingReel;
use App\Models\Organization;
use App\Models\PropertyListing;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketingReelUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_property_marketing_reels_use_the_configured_plan_limit(): void
    {
        $this->seed();
        Storage::fake('public');

        $admin = User::query()->where('email', 'realestate@demo.briksy.com')->firstOrFail();
        $property = PropertyListing::query()->where('org_id', $admin->organization_id)->firstOrFail();
        $plan = SubscriptionPlan::query()->where('plan_family', 'property_owner')->where('name', 'Bronze')->firstOrFail();
        $features = collect($plan->features ?? [])->map(function (array $feature): array {
            if (($feature['name'] ?? '') === 'Reels') {
                $feature['enabled'] = true;
                $feature['value'] = 1;
            }
            return $feature;
        })->all();
        $plan->update(['features' => $features]);
        $admin->organization()->update(['plan_id' => $plan->id]);
        $admin->organization->currentSubscription()->update(['subscription_plan_id' => $plan->id, 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin']);

        $this->post('/api/admin/marketing-reels/property/'.$property->id, [
            'reels' => [UploadedFile::fake()->create('first.mp4', 100, 'video/mp4')],
        ])->assertCreated();

        $this->post('/api/admin/marketing-reels/property/'.$property->id, [
            'reels' => [UploadedFile::fake()->create('second.mp4', 100, 'video/mp4')],
        ])->assertStatus(422)->assertJsonPath('code', 'PLAN_REELS_LIMIT_REACHED');

        $this->assertSame(1, MarketingReel::query()->where('model_id', $property->id)->count());
    }

    public function test_another_organization_cannot_manage_a_property_reel(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'realestate@demo.briksy.com')->firstOrFail();
        $other = User::query()->where('email', 'trades@demo.briksy.com')->firstOrFail();
        $property = PropertyListing::query()->where('org_id', $admin->organization_id)->firstOrFail();
        Sanctum::actingAs($other, ['admin']);

        $this->post('/api/admin/marketing-reels/property/'.$property->id, [
            'reels' => [UploadedFile::fake()->create('blocked.mp4', 100, 'video/mp4')],
        ])->assertForbidden();
    }

    public function test_property_detail_includes_uploaded_marketing_reels(): void
    {
        $this->seed();
        Storage::fake('public');

        $admin = User::query()->where('email', 'realestate@demo.briksy.com')->firstOrFail();
        $property = PropertyListing::query()->where('org_id', $admin->organization_id)->firstOrFail();
        Sanctum::actingAs($admin, ['admin']);

        $upload = $this->post('/api/admin/marketing-reels/property/'.$property->id, [
            'reels' => [UploadedFile::fake()->create('property-reel.mp4', 100, 'video/mp4')],
        ])->assertCreated();

        $reelId = $upload->json('data.items.0.id');
        $this->post('/api/admin/marketing-reels/'.$reelId.'/thumbnail', [
            'thumbnail' => UploadedFile::fake()->image('property-reel-thumbnail.jpg'),
        ])->assertOk();

        $this->get('/api/admin/properties/'.$property->generated_id)
            ->assertOk()
            ->assertJsonCount(1, 'data.shorts')
            ->assertJsonPath('data.shorts.0.url', fn (string $url): bool => str_contains($url, '/api/marketing-reels/'))
            ->assertJsonPath('data.shorts.0.thumbnail_url', fn (string $url): bool => str_contains($url, '/api/marketing-reels/'.$reelId.'/thumbnail'));

        $this->get('/api/marketing-reels/'.$reelId.'/thumbnail')->assertOk();
    }

    public function test_buyer_agent_reel_is_served_and_can_be_removed(): void
    {
        $this->seed();
        Storage::fake('public');

        $admin = User::query()->where('email', 'buyersagent@demo.briksy.com')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $plan = SubscriptionPlan::query()->where('plan_family', 'buyers_agent')->where('name', 'Enterprise')->firstOrFail();
        $features = collect($plan->features ?? [])->map(function (array $feature): array {
            if (($feature['name'] ?? '') === 'Reels') {
                $feature['enabled'] = true;
                $feature['value'] = 2;
            }
            return $feature;
        })->all();
        $plan->update(['features' => $features]);
        $organization->update(['plan_id' => $plan->id]);
        $organization->currentSubscription()->update([
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addDay(),
        ]);
        Sanctum::actingAs($admin, ['admin']);

        $response = $this->post('/api/admin/marketing-reels/organization/'.$organization->id, [
            'reels' => [UploadedFile::fake()->create('buyer-profile.mp4', 100, 'video/mp4')],
        ])->assertCreated();

        $reelId = $response->json('data.items.0.id');
        $reel = MarketingReel::query()->findOrFail($reelId);
        Storage::disk('public')->assertExists(preg_replace('#^storage/#', '', $reel->file_url));
        $this->get('/api/marketing-reels/'.$reel->id)->assertOk();
        $this->delete('/api/admin/marketing-reels/'.$reel->id)->assertOk();
        $this->assertSoftDeleted('marketing_reels', ['id' => $reel->id]);
        Storage::disk('public')->assertMissing(preg_replace('#^storage/#', '', $reel->file_url));
    }
}
