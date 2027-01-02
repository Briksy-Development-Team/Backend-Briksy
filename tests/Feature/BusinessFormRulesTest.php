<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesBusinessUsers;
use Tests\Support\UsesMysqlDatabase;
use Tests\TestCase;

class BusinessFormRulesTest extends TestCase
{
    use CreatesBusinessUsers;
    use UsesMysqlDatabase;

    private const BUILDER_FEATURES = ['Projects', 'Display Homes', 'House & Land Packages', 'Home Designs', 'Inclusion Packages', 'Images', 'Videos', 'Staff'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
    }

    public function test_opening_hours_save_and_optional_details_can_be_cleared(): void
    {
        $owner = $this->actingAsOwner('builders', self::BUILDER_FEATURES);
        $url = "/api/admin/businesses/{$owner->organization_id}";
        $hours = ['monday' => ['closed' => false, 'intervals' => [['open' => '09:00', 'close' => '17:00']]]];

        $this->putJson($url, ['opening_hours' => $hours])->assertOk();
        $this->assertSame('09:00', $owner->organization->fresh()->opening_hours['monday']['intervals'][0]['open']);

        $this->putJson($url, ['website' => 'https://example.com/a', 'description' => 'About us'])->assertOk();
        $this->putJson($url, ['website' => null, 'description' => null])->assertOk();
        $organization = $owner->organization->fresh();
        $this->assertNull($organization->website);
        $this->assertNull($organization->description);
        $this->assertSame('09:00', $organization->opening_hours['monday']['intervals'][0]['open']);
    }

    public function test_builder_listings_reject_bad_postcodes_and_image_addresses(): void
    {
        $this->actingAsOwner('builders', self::BUILDER_FEATURES);

        foreach (['display-homes', 'house-land-packages'] as $page) {
            $this->postJson("/api/admin/{$page}", ['name' => 'Bad', 'postcode' => 'ABC!!', 'images' => ['not a url']])
                ->assertStatus(422)->assertJsonValidationErrors(['postcode', 'images.0']);
            $this->postJson("/api/admin/{$page}", ['name' => 'Good', 'postcode' => '0800', 'images' => ['https://example.com/a.jpg']])->assertCreated();
        }
    }

    public function test_inclusion_package_price_keeps_cents(): void
    {
        $this->actingAsOwner('builders', self::BUILDER_FEATURES);

        $this->postJson('/api/admin/inclusion-packages', ['name' => 'Gold', 'price' => 1234.56])->assertCreated();
        $this->assertDatabaseHas('inclusion_packages', ['name' => 'Gold', 'price' => '1234.56']);
    }

    public function test_builder_profile_saves_colours_and_checks_social_links(): void
    {
        $this->actingAsOwner('builders', self::BUILDER_FEATURES);

        $this->putJson('/api/admin/builder-profile', ['social_links' => ['facebook' => 'my page']])
            ->assertStatus(422)->assertJsonValidationErrors('social_links.facebook');
        $this->putJson('/api/admin/builder-profile', ['brand_colours' => ['primary' => '#112233'], 'social_links' => ['facebook' => 'https://facebook.com/a']])->assertOk();
        $this->getJson('/api/admin/builder-profile')->assertOk()
            ->assertJsonFragment(['brand_colours' => ['primary' => '#112233']])
            ->assertJsonFragment(['social_links' => ['facebook' => 'https://facebook.com/a']]);
    }

    public function test_brief_budget_must_be_in_order(): void
    {
        $this->actingAsOwner('buyers_agent', ['Buyer Briefs']);

        $this->postJson('/api/admin/buyer-briefs', ['client_name' => 'A', 'budget_min' => 900000, 'budget_max' => 100])
            ->assertStatus(422)->assertJsonValidationErrors('budget_max');
        $this->postJson('/api/admin/buyer-briefs', ['client_name' => 'A', 'budget_max' => 100])->assertSuccessful();
        $this->postJson('/api/admin/buyer-briefs', ['client_name' => 'B', 'budget_min' => 100, 'budget_max' => 100])->assertSuccessful();
    }

    public function test_billing_counts_the_same_staff_seats_as_staff_management(): void
    {
        $owner = $this->actingAsOwner('builders', self::BUILDER_FEATURES);
        $this->postJson('/api/admin/staff', ['name' => 'Sam', 'email' => 'sam@example.test', 'phone' => '0412345678', 'password' => 'Correct1!', 'password_confirmation' => 'Correct1!'])
            ->assertSuccessful();

        $this->assertSame(1, app(PlanCapabilityResolver::class)->staffSeatsUsed($owner->organization_id));
        $this->postJson('/api/admin/staff', ['name' => 'Sam', 'email' => 'sam@example.test', 'phone' => '0412345679', 'password' => 'Correct1!', 'password_confirmation' => 'Correct1!'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    private function actingAsOwner(string $family, array $features): User
    {
        $owner = $this->businessOwner($family, $features);
        Sanctum::actingAs($owner);

        return $owner;
    }
}
