<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PropertyListing;
use App\Models\Review;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeekerApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\DynamicIdSettingSeeder::class);
    }

    public function test_seeker_can_register(): void
    {
        $response = $this->postJson('/api/seeker/auth/register', [
            'name' => 'Jamie Seeker',
            'email' => 'jamie@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Seeker registered successfully.')
            ->assertJsonPath('data.email', 'jamie@example.com')
            ->assertJsonPath('data.roles.0', 'seeker');

        $this->assertDatabaseHas('users', [
            'email' => 'jamie@example.com',
        ]);

        $this->assertDatabaseHas('roles', [
            'name' => 'seeker',
        ]);
    }

    public function test_property_search_returns_standard_response_shape(): void
    {
        $type = OrganizationType::create([
            'name' => 'Builder',
            'slug' => 'builder',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Harbor Homes',
            'slug' => 'harbor-homes',
            'abn' => '12345678901',
            'contact_email' => 'hello@harbor.test',
            'is_verified' => true,
        ]);

        $creator = User::create([
            'name' => 'Staff User',
            'email' => 'staff@example.com',
            'password_hash' => 'password',
            'organization_id' => $organization->id,
        ]);

        PropertyListing::create([
            'org_id' => $organization->id,
            'creator_id' => $creator->id,
            'title' => 'Sydney Harbor Apartment',
            'description' => 'Waterfront apartment.',
            'status' => 'Published',
            'suburb' => 'Sydney',
            'state' => 'WA',
            'postcode' => '2000',
        ]);

        $response = $this->getJson('/api/seeker/properties?search=WA');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Property listings retrieved successfully.')
            ->assertJsonPath('data.0.title', 'Sydney Harbor Apartment')
            ->assertJsonStructure([
                'success',
                'message',
                'data',
                'meta' => [
                    'pagination' => [
                        'current_page',
                        'per_page',
                        'total',
                        'last_page',
                        'from',
                        'to',
                        'has_more_pages',
                    ],
                ],
            ]);
    }

    public function test_organization_search_filters_by_service_slug(): void
    {
        $type = OrganizationType::create([
            'name' => 'Mortgage Broker',
            'slug' => 'mortgage-broker',
        ]);

        $service = Service::create([
            'type_id' => $type->id,
            'name' => 'Refinancing',
            'slug' => 'refinancing',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Apex Lending',
            'slug' => 'apex-lending',
            'abn' => '22345678901',
            'contact_email' => 'hello@apex.test',
        ]);

        $organization->services()->attach($service->id, [
            'id' => (string) str()->uuid(),
            'description' => 'Refinancing support',
            'starting_price' => 99,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/seeker/organizations?service_slug=refinancing');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'apex-lending');
    }

    public function test_organization_detail_can_be_loaded_by_slug(): void
    {
        $type = OrganizationType::create([
            'name' => 'Builder',
            'slug' => 'builders',
        ]);

        Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Blueprint Builders',
            'slug' => 'blueprint-builders',
            'abn' => '52345678901',
            'contact_email' => 'hello@blueprint.test',
            'is_verified' => true,
        ]);

        $this->getJson('/api/seeker/organizations/blueprint-builders')
            ->assertOk()
            ->assertJsonPath('data.name', 'Blueprint Builders')
            ->assertJsonPath('data.slug', 'blueprint-builders');
    }

    public function test_organization_detail_returns_only_its_public_review_data(): void
    {
        $type = OrganizationType::create([
            'name' => 'Buyer Agents',
            'slug' => 'buyers-agent',
            'module' => 'Agents',
            'capability_profile' => 'buyers-agent',
        ]);

        $organization = Organization::create([
            'type_id' => $type->id,
            'name' => 'Buyer Edge Partners',
            'slug' => 'buyer-edge-partners',
            'abn' => '72345678901',
            'opening_hours' => [
                'monday' => ['closed' => false, 'intervals' => [['open' => '09:00', 'close' => '17:00']]],
                'sunday' => ['closed' => true, 'intervals' => []],
            ],
        ]);

        $otherOrganization = Organization::create([
            'type_id' => $type->id,
            'name' => 'Other Agency',
            'slug' => 'other-agency',
            'abn' => '82345678901',
        ]);

        $reviewer = User::create([
            'name' => 'Jamie Reviewer',
            'email' => 'reviewer@example.com',
            'password_hash' => 'password',
        ]);

        Review::create([
            'user_id' => $reviewer->id,
            'organization_id' => $organization->id,
            'rating' => 5,
            'comment' => 'Excellent local guidance.',
        ]);
        Review::create([
            'user_id' => $reviewer->id,
            'organization_id' => $otherOrganization->id,
            'rating' => 1,
            'comment' => 'This must not leak.',
        ]);

        $this->getJson('/api/seeker/organizations/'.$organization->slug)
            ->assertOk()
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.opening_hours.monday.intervals.0.open', '09:00')
            ->assertJsonPath('data.opening_hours.sunday.closed', true)
            ->assertJsonPath('data.reviews_count', 1)
            ->assertJsonPath('data.reviews.0.author', 'Jamie Reviewer')
            ->assertJsonPath('data.reviews.0.text', 'Excellent local guidance.')
            ->assertJsonMissing(['text' => 'This must not leak']);
    }

    public function test_inactive_organization_types_are_not_publicly_visible(): void
    {
        $type = OrganizationType::create([
            'name' => 'Inactive Agents',
            'slug' => 'inactive-agents',
            'is_active' => false,
        ]);

        $organization = Organization::create([
            'type_id' => $type->id,
            'name' => 'Hidden Agency',
            'slug' => 'hidden-agency',
            'abn' => '92345678901',
        ]);

        $this->getJson('/api/seeker/organizations/'.$organization->slug)->assertNotFound();
        $this->getJson('/api/seeker/organizations')->assertJsonMissing(['slug' => 'hidden-agency']);
    }

    public function test_organization_rating_tracks_review_lifecycle(): void
    {
        $type = OrganizationType::create(['name' => 'Rating Agents', 'slug' => 'rating-agents']);
        $organization = Organization::create([
            'type_id' => $type->id,
            'name' => 'Rating Agency',
            'slug' => 'rating-agency',
            'abn' => '93345678901',
        ]);
        $reviewer = User::create([
            'name' => 'Rating Reviewer',
            'email' => 'rating-reviewer@example.com',
            'password_hash' => 'password',
        ]);

        $review = Review::create([
            'user_id' => $reviewer->id,
            'organization_id' => $organization->id,
            'rating' => 5,
            'comment' => 'Excellent.',
        ]);
        $this->assertSame(5.0, (float) $organization->fresh()->avg_org_rating);

        $review->update(['rating' => 3]);
        $this->assertSame(3.0, (float) $organization->fresh()->avg_org_rating);

        $review->delete();
        $this->assertSame(0.0, (float) $organization->fresh()->avg_org_rating);

        $review->restore();
        $this->assertSame(3.0, (float) $organization->fresh()->avg_org_rating);
    }

    public function test_soft_deactivated_organizations_are_not_publicly_visible(): void
    {
        $type = OrganizationType::create([
            'name' => 'Builders',
            'slug' => 'builders',
            'is_active' => true,
        ]);

        $organization = Organization::create([
            'type_id' => $type->id,
            'name' => 'Deactivated Builder',
            'slug' => 'deactivated-builder',
            'abn' => '92345678902',
        ]);
        $organization->delete();

        $this->getJson('/api/seeker/organizations/deactivated-builder')->assertNotFound();
    }

    public function test_seeker_can_create_guest_inquiry(): void
    {
        $type = OrganizationType::create([
            'name' => 'Conveyancer',
            'slug' => 'conveyancer',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Clear Title Partners',
            'slug' => 'clear-title-partners',
            'abn' => '32345678901',
            'contact_email' => 'hello@clear-title.test',
        ]);

        $response = $this->postJson('/api/seeker/inquiries', [
            'organization_id' => $organization->id,
            'subject' => 'Need conveyancing support',
            'message' => 'Please contact me about settlement support.',
            'seeker_name' => 'Jamie Seeker',
            'seeker_email' => 'jamie@example.com',
            'seeker_phone' => '+61 400 000 000',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.seeker.email', 'jamie@example.com');

        $this->assertDatabaseHas('inquiries', [
            'organization_id' => $organization->id,
            'seeker_email' => 'jamie@example.com',
            'status' => 'new',
        ]);
    }

    public function test_super_admin_can_list_property_inquiries(): void
    {
        $type = OrganizationType::create([
            'name' => 'Real Estate Agency',
            'slug' => 'real-estate-agency',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Harborview Realty',
            'slug' => 'harborview-realty',
            'abn' => '62345678901',
            'contact_email' => 'hello@harborview.test',
        ]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super@example.com',
            'password_hash' => 'secret123',
        ]);

        $superAdminRole = Role::query()->firstOrCreate(
            ['name' => 'super_admin'],
            ['scope' => 'global', 'is_system' => true]
        );

        $superAdmin->roles()->attach($superAdminRole->id, [
            'id' => (string) str()->uuid(),
            'organization_id' => null,
        ]);

        $creator = User::create([
            'name' => 'Property Admin',
            'email' => 'property-admin@example.com',
            'password_hash' => 'secret123',
            'organization_id' => $organization->id,
        ]);

        $property = PropertyListing::create([
            'org_id' => $organization->id,
            'creator_id' => $creator->id,
            'title' => 'Harborview Townhouse',
            'status' => 'Published',
        ]);

        $this->postJson('/api/seeker/inquiries', [
            'organization_id' => $organization->id,
            'property_listing_id' => $property->id,
            'subject' => 'Inspection request',
            'message' => 'Can I inspect this property?',
            'seeker_name' => 'Jamie Seeker',
            'seeker_email' => 'jamie-admin-list@example.com',
            'seeker_phone' => '+61 400 000 001',
        ])->assertCreated();

        Sanctum::actingAs($superAdmin, ['super_admin']);

        $this->getJson('/api/super-admin/inquiries?filter[property_listing_id]='.$property->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.property_title', 'Harborview Townhouse')
            ->assertJsonPath('data.0.organization_name', 'Harborview Realty')
            ->assertJsonPath('data.0.seeker_email', 'jamie-admin-list@example.com');
    }

    public function test_seeker_can_add_and_list_property_favorites(): void
    {
        $user = User::create([
            'name' => 'Jamie Seeker',
            'email' => 'jamie-fav@example.com',
            'password_hash' => 'secret123',
        ]);

        $seekerRole = Role::query()->firstOrCreate(
            ['name' => 'seeker'],
            ['scope' => 'global', 'is_system' => true]
        );

        $user->roles()->attach($seekerRole->id, [
            'id' => (string) str()->uuid(),
            'organization_id' => null,
        ]);

        Sanctum::actingAs($user, ['seeker']);

        $type = OrganizationType::create([
            'name' => 'Builder',
            'slug' => 'builder',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Harbor Homes',
            'slug' => 'harbor-homes-fav',
            'abn' => '42345678901',
            'contact_email' => 'hello@harbor-fav.test',
        ]);

        $property = PropertyListing::create([
            'org_id' => $organization->id,
            'creator_id' => $user->id,
            'title' => 'Favorite Apartment',
            'status' => 'Published',
        ]);

        $storeResponse = $this->postJson('/api/seeker/favorites', [
            'user_id' => $user->id,
            'type' => 'property',
            'target_id' => $property->id,
        ]);

        $storeResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', 'property')
            ->assertJsonPath('data.target.title', 'Favorite Apartment');

        $listResponse = $this->getJson('/api/seeker/favorites?user_id='.$user->id.'&type=property');

        $listResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.target.title', 'Favorite Apartment');
    }

    public function test_seeker_can_leave_review_for_organization(): void
    {
        $user = User::create([
            'name' => 'Jamie Reviewer',
            'email' => 'jamie-review@example.com',
            'password_hash' => 'secret123',
        ]);

        $seekerRole = Role::query()->firstOrCreate(
            ['name' => 'seeker'],
            ['scope' => 'global', 'is_system' => true]
        );

        $user->roles()->attach($seekerRole->id, [
            'id' => (string) str()->uuid(),
            'organization_id' => null,
        ]);

        Sanctum::actingAs($user, ['seeker']);

        $type = OrganizationType::create([
            'name' => 'Mortgage Broker',
            'slug' => 'mortgage-broker-review',
        ]);

        $organization = Organization::create([
            'plan_id' => null,
            'type_id' => $type->id,
            'name' => 'Apex Lending Review',
            'slug' => 'apex-lending-review',
            'abn' => '52345678901',
            'contact_email' => 'hello@apex-review.test',
        ]);

        $response = $this->postJson('/api/seeker/reviews', [
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'rating' => 5,
            'comment' => 'Very responsive team.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.organization_id', $organization->id);

        $this->assertDatabaseHas('reviews', [
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'rating' => 5,
        ]);

        $this->assertSame(5.0, (float) $organization->fresh()->avg_org_rating);
    }

    public function test_admin_can_register_and_receive_bearer_token(): void
    {
        $this->seed();
        config()->set('services.abn_lookup.guid', 'test-guid');
        Http::fake([
            '*' => Http::response($this->successfulSoapResponse('Main Admin Co'), 200),
        ]);

        $response = $this->postJson('/api/admin/auth/register', [
            'first' => 'Main',
            'last' => 'Admin',
            'email' => 'admin@example.com',
            'business_name' => 'Main Admin Co',
            'trading_name' => 'Main Admin',
            'business_type' => 'company',
            'abn_number' => '51824753556',
            'contact_phone' => '+61 400 111 222',
            'address' => '12 Example Street, Sydney NSW 2000',
            'state' => 'NSW',
            'postcode' => '2000',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Admin registered successfully.')
            ->assertJsonPath('data.user.email', 'admin@example.com')
            ->assertJsonPath('data.user.roles.0', 'admin')
            ->assertJsonPath('data.token_type', 'Bearer');

        $this->assertDatabaseHas('roles', [
            'name' => 'admin',
        ]);
    }

    public function test_admin_or_admin_staff_can_login_with_valid_credentials(): void
    {
        $user = User::create([
            'name' => 'Team Admin',
            'email' => 'team-admin@example.com',
            'password_hash' => 'secret1234',
        ]);

        $adminRole = Role::query()->create([
            'name' => 'admin',
            'scope' => 'global',
            'is_system' => true,
        ]);

        $user->roles()->attach($adminRole->id, [
            'id' => (string) str()->uuid(),
            'organization_id' => null,
        ]);

        $response = $this->postJson('/api/admin/auth/login', [
            'email' => 'team-admin@example.com',
            'password' => 'secret1234',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Login successful.')
            ->assertJsonPath('data.user.roles.0', 'admin')
            ->assertJsonPath('data.token_type', 'Bearer');
    }

    public function test_only_admin_can_register_admin_staff(): void
    {
        $seeker = User::create([
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password_hash' => 'secret1234',
        ]);

        Sanctum::actingAs($seeker, ['*']);

        $forbiddenResponse = $this->postJson('/api/admin/auth/register-staff', [
            'first' => 'Staff',
            'last' => 'One',
            'email' => 'staff1@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ]);

        $forbiddenResponse->assertForbidden()
            ->assertJsonPath('message', 'Only admin users can register admin staff.');

        $admin = User::create([
            'name' => 'Main Admin',
            'email' => 'main-admin@example.com',
            'password_hash' => 'secret1234',
        ]);

        $adminRole = Role::query()->firstOrCreate(
            ['name' => 'admin'],
            ['scope' => 'global', 'is_system' => true]
        );

        $admin->roles()->attach($adminRole->id, [
            'id' => (string) str()->uuid(),
            'organization_id' => null,
        ]);

        Sanctum::actingAs($admin, ['admin']);

        $successResponse = $this->postJson('/api/admin/auth/register-staff', [
            'first' => 'Staff',
            'last' => 'One',
            'email' => 'staff1@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ]);

        $successResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Admin staff registered successfully.')
            ->assertJsonPath('data.user.roles.0', 'admin_staff')
            ->assertJsonPath('data.token_type', 'Bearer');

        $this->assertDatabaseHas('roles', [
            'name' => 'admin_staff',
        ]);
    }

    private function successfulSoapResponse(string $entityName): string
    {
        return str_replace(
            'Main Admin Co',
            $entityName,
            <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <SearchByABNv202001Response xmlns="http://abr.business.gov.au/ABRXMLSearch/">
      <ABRPayloadSearchResults>
        <request />
        <response>
          <businessEntity>
            <ABN><identifierValue>51824753556</identifierValue></ABN>
            <entityStatus><entityStatusCode>Active</entityStatusCode><effectiveFrom>2010-01-01</effectiveFrom></entityStatus>
            <entityType><entityTypeCode>PRV</entityTypeCode><entityDescription>Australian Private Company</entityDescription></entityType>
            <goodsAndServicesTax><effectiveFrom>2010-01-01</effectiveFrom></goodsAndServicesTax>
            <mainName><organisationName>Main Admin Co</organisationName></mainName>
            <mainBusinessPhysicalAddress><stateCode>NSW</stateCode><postcode>2000</postcode></mainBusinessPhysicalAddress>
          </businessEntity>
        </response>
      </ABRPayloadSearchResults>
    </SearchByABNv202001Response>
  </soap:Body>
</soap:Envelope>
XML
        );
    }
}
