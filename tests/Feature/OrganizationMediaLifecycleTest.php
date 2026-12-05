<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationMediaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_builder_and_buyer_media_can_be_uploaded_replaced_and_served(): void
    {
        $this->seed();
        Storage::fake('public');

        foreach (['builder@demo.briksy.com', 'buyersagent@demo.briksy.com'] as $email) {
            $admin = User::query()->where('email', $email)->firstOrFail();
            $organization = Organization::query()->findOrFail($admin->organization_id);
            $this->activateBusinessProfile($organization);
            Sanctum::actingAs($admin, ['admin']);

            $first = $this->post('/api/admin/businesses/'.$organization->id.'/media', [
                'profile_image' => UploadedFile::fake()->image($email.'-first.png', 80, 80),
                'banner_image' => UploadedFile::fake()->image($email.'-first-banner.png', 1200, 300),
            ])->assertOk();

            $firstOrganization = $organization->fresh();
            $firstProfilePath = $this->storagePath($firstOrganization->logo_url);
            $firstBannerPath = $this->storagePath($firstOrganization->banner_url);
            Storage::disk('public')->assertExists($firstProfilePath);
            Storage::disk('public')->assertExists($firstBannerPath);
            $this->assertStringContainsString('/api/organization-media/'.$organization->id.'/profile', (string) $first->json('data.logo_url'));
            $this->assertStringContainsString('/api/organization-media/'.$organization->id.'/banner', (string) $first->json('data.banner_url'));

            $this->post('/api/admin/businesses/'.$organization->id.'/media', [
                'profile_image' => UploadedFile::fake()->image($email.'-replacement.png', 90, 90),
                'banner_image' => UploadedFile::fake()->image($email.'-replacement-banner.png', 1400, 350),
            ])->assertOk();

            $replacement = $organization->fresh();
            $replacementProfilePath = $this->storagePath($replacement->logo_url);
            $replacementBannerPath = $this->storagePath($replacement->banner_url);
            $this->assertNotSame($firstProfilePath, $replacementProfilePath);
            $this->assertNotSame($firstBannerPath, $replacementBannerPath);
            Storage::disk('public')->assertMissing($firstProfilePath);
            Storage::disk('public')->assertMissing($firstBannerPath);
            Storage::disk('public')->assertExists($replacementProfilePath);
            Storage::disk('public')->assertExists($replacementBannerPath);

            $this->get('/api/organization-media/'.$organization->id.'/profile')->assertOk();
            $this->get('/api/organization-media/'.$organization->id.'/banner')->assertOk();
        }
    }

    public function test_organization_media_is_isolated_and_validated(): void
    {
        $this->seed();
        Storage::fake('public');
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $buyer = Organization::query()->where('slug', 'buyer-edge-partners')->firstOrFail();
        $this->activateBusinessProfile($builder->organization);
        Sanctum::actingAs($builder, ['admin']);

        $this->post('/api/admin/businesses/'.$buyer->id.'/media', [
            'profile_image' => UploadedFile::fake()->image('blocked.png'),
        ])->assertForbidden();

        $this->post('/api/admin/businesses/'.$builder->organization_id.'/media', [
            'profile_image' => UploadedFile::fake()->create('blocked.gif', 100, 'image/gif'),
        ])->assertUnprocessable();
    }

    private function activateBusinessProfile(Organization $organization): void
    {
        $planName = $organization->organizationType?->slug === 'builders' ? 'Builder Enterprise' : 'Enterprise';
        $plan = SubscriptionPlan::query()->where('name', $planName)->firstOrFail();
        $features = collect($plan->features ?? [])->map(function (array $feature): array {
            if (in_array($feature['name'] ?? '', ['Business Profile', 'Custom Branding'], true)) {
                $feature['enabled'] = true;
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
    }

    private function storagePath(?string $url): string
    {
        return preg_replace('#^storage/#', '', ltrim((string) $url, '/')) ?? '';
    }
}
