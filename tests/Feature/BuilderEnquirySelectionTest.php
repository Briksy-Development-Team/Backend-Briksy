<?php

namespace Tests\Feature;

use App\Models\BuilderEnquiry;
use App\Models\BuilderEnquiryCommunication;
use App\Models\BuilderProject;
use App\Models\MarketingReel;
use App\Models\Media;
use App\Models\BuilderAnalyticsEvent;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\BuilderCatalogueApprovalEvent;
use App\Models\BuilderProfile;
use App\Models\BuilderProfileApprovalEvent;
use App\Models\HomeDesign;
use App\Models\HomeDesignApprovalEvent;
use App\Models\HomeDesignFacade;
use App\Models\HomeDesignInteriorOption;
use App\Models\HomeDesignVariant;
use App\Models\InclusionPackage;
use App\Models\PropertyListing;
use App\Models\User;
use App\Support\Properties\PropertyWorkflow;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BuilderEnquirySelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_builder_can_create_a_reusable_home_design_without_a_physical_address(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        Sanctum::actingAs($builder, ['*']);

        $response = $this->postJson('/api/admin/home-designs', [
            'name' => 'Reusable Coastal 220',
            'reference' => 'RC-220',
            'slug' => 'reusable-coastal-220-test',
            'specifications' => ['bedrooms' => 4, 'total_floor_area_sqm' => 220],
            'pricing' => ['pricing_status' => 'starting_from', 'starting_price' => 485000],
        ])->assertCreated();

        $this->assertDatabaseHas('home_designs', [
            'id' => $response->json('data.id'),
            'organization_id' => $builder->organization_id,
            'name' => 'Reusable Coastal 220',
        ]);
    }

    public function test_house_land_package_can_link_only_an_available_published_land_listing_owned_by_builder(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        Sanctum::actingAs($builder, ['*']);
        $land = PropertyListing::create([
            'org_id' => $builder->organization_id,
            'creator_id' => $builder->id,
            'title' => 'Published land parcel',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
            'transaction_status' => 'available',
            'land_area_sqm' => 420,
            'suburb' => 'Werribee',
            'state' => 'VIC',
            'postcode' => '3030',
        ]);
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Werribee Linked Design',
            'slug' => 'werribee-linked-design-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);

        $response = $this->postJson('/api/admin/house-land-packages', [
            'name' => 'Werribee House & Land',
            'slug' => 'werribee-house-land-linked-test',
            'home_design_id' => $design->id,
            'land_property_listing_id' => $land->id,
        ])->assertCreated();

        $this->assertDatabaseHas('builder_house_land_packages', [
            'id' => $response->json('data.id'),
            'land_property_listing_id' => $land->id,
        ]);

        $package = BuilderHouseLandPackage::query()->findOrFail($response->json('data.id'));
        $package->update(['status' => 'published', 'availability_status' => 'available']);
        $this->getJson('/api/seeker/house-land-packages/' . $package->id)->assertOk();
        $this->getJson('/api/seeker/home-designs/' . $design->id)->assertOk()->assertJsonCount(1, 'data.house_land_packages');

        $land->update(['transaction_status' => 'sold']);
        $this->getJson('/api/seeker/house-land-packages/' . $package->id)->assertNotFound();
        $this->getJson('/api/seeker/home-designs/' . $design->id)->assertOk()->assertJsonCount(0, 'data.house_land_packages');
        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'house_land_package_id' => $package->id,
            'name' => 'Buyer after sale',
            'email' => 'sold-package@example.test',
        ])->assertNotFound();
        $this->postJson('/api/admin/house-land-packages', [
            'name' => 'Sold land should fail',
            'slug' => 'sold-land-house-package-test',
            'land_property_listing_id' => $land->id,
        ])->assertStatus(422);
    }

    public function test_public_enquiry_validates_options_and_stores_server_snapshot(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Harbour 240',
            'reference' => 'HAR-240',
            'slug' => 'harbour-240-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
            'specifications' => ['bedrooms' => 4],
            'pricing' => ['starting_price' => 420000],
        ]);
        $variant = HomeDesignVariant::create(['home_design_id' => $design->id, 'name' => '240 Standard', 'reference' => 'STD', 'status' => 'active', 'pricing' => ['base_price' => 420000]]);
        $facade = HomeDesignFacade::create(['home_design_id' => $design->id, 'name' => 'Coastal', 'status' => 'active', 'is_primary' => true, 'variant_ids' => [$variant->id]]);
        $option = HomeDesignInteriorOption::create(['home_design_id' => $design->id, 'category' => 'Kitchen', 'name' => 'Stone benchtop', 'status' => 'active', 'variant_ids' => [$variant->id]]);
        $package = InclusionPackage::create(['organization_id' => $builder->organization_id, 'name' => 'Essentials', 'type' => 'standard', 'status' => 'active', 'price' => 0]);
        $design->inclusionPackages()->attach($package->id, ['is_default' => false, 'additional_cost' => 0]);

        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'variant_id' => $variant->id,
            'facade_id' => $facade->id,
            'interior_option_ids' => [$option->id],
            'inclusion_package_ids' => [$package->id],
            'name' => 'Jamie Buyer',
            'email' => 'jamie-builder@example.test',
            'land_status' => 'looking_for_land',
        ])->assertCreated();

        $enquiry = BuilderEnquiry::query()->where('email', 'jamie-builder@example.test')->firstOrFail();
        $this->assertSame('Harbour 240', $enquiry->selection_snapshot['home_design']['name']);
        $this->assertSame('Coastal', $enquiry->selection_snapshot['facade']['name']);
        $this->assertSame('Stone benchtop', $enquiry->selection_snapshot['interior_options'][0]['name']);
        $this->assertSame('Essentials', $enquiry->selection_snapshot['inclusion_packages'][0]['name']);
        $this->assertSame(420000, $enquiry->selection_snapshot['pricing_summary']['base_price']);
        $this->assertSame(420000, $enquiry->selection_snapshot['pricing_summary']['known_total']);
    }

    public function test_public_enquiry_rejects_option_from_another_design(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $first = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'First Design', 'slug' => 'first-design-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $second = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'Second Design', 'slug' => 'second-design-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $foreignOption = HomeDesignInteriorOption::create(['home_design_id' => $second->id, 'category' => 'Kitchen', 'name' => 'Foreign option', 'status' => 'active']);

        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'home_design_id' => $first->id,
            'interior_option_ids' => [$foreignOption->id],
            'name' => 'Jamie Buyer',
            'email' => 'invalid-selection@example.test',
        ])->assertStatus(422);
    }

    public function test_single_approved_facade_is_selected_automatically(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Fixed Exterior Design',
            'slug' => 'fixed-exterior-design-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);
        $facade = HomeDesignFacade::create([
            'home_design_id' => $design->id,
            'name' => 'Builder Standard Facade',
            'status' => 'active',
            'is_primary' => true,
        ]);

        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Fixed Exterior Buyer',
            'email' => 'fixed-exterior-buyer@example.test',
        ])->assertCreated();

        $this->assertSame(
            $facade->id,
            BuilderEnquiry::query()->where('email', 'fixed-exterior-buyer@example.test')->firstOrFail()->selection_snapshot['facade']['id'],
        );
    }

    public function test_public_builder_enquiry_rejects_non_australian_mobile_numbers(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();

        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'name' => 'Jamie Buyer',
            'email' => 'invalid-mobile-builder@example.test',
            'mobile_number' => '0400000000',
        ])->assertStatus(422)->assertJsonValidationErrors(['mobile_number']);
    }

    public function test_public_enquiry_hides_published_children_of_an_unpublished_design(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Unpublished Parent Design',
            'slug' => 'unpublished-parent-design-test',
            'status' => PropertyWorkflow::STATUS_DRAFT,
        ]);
        $displayHome = BuilderDisplayHome::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Stale Published Display',
            'slug' => 'stale-published-display-test',
            'status' => 'published',
        ]);
        $package = BuilderHouseLandPackage::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Stale Published Package',
            'slug' => 'stale-published-package-test',
            'status' => 'published',
        ]);

        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'display_home_id' => $displayHome->id,
            'name' => 'Stale Display Lead',
            'email' => 'stale-display-lead@example.test',
        ])->assertNotFound();
        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'house_land_package_id' => $package->id,
            'name' => 'Stale Package Lead',
            'email' => 'stale-package-lead@example.test',
        ])->assertNotFound();
    }

    public function test_land_compatibility_is_preliminary_and_dimension_aware(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Narrow Lot Design',
            'slug' => 'narrow-lot-design-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
            'specifications' => ['minimum_lot_width' => 12, 'minimum_lot_depth' => 30, 'minimum_lot_area_sqm' => 360],
        ]);

        $this->postJson('/api/seeker/home-designs/'.$design->id.'/land-compatibility', [
            'lot_width' => 10,
            'lot_depth' => 32,
            'lot_area_sqm' => 400,
        ])->assertOk()->assertJsonPath('data.status', 'potentially_incompatible');

        $this->postJson('/api/seeker/home-designs/'.$design->id.'/land-compatibility', [
            'lot_width' => 12,
            'lot_depth' => 30,
            'lot_area_sqm' => 360,
        ])->assertOk()->assertJsonPath('data.status', 'potentially_compatible')->assertJsonPath('data.comparisons.lot_width.passes', true);
    }

    public function test_catalogue_analytics_is_scoped_to_published_builder_entities(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $other = User::query()->where('email', 'realestate@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'Analytics Design', 'slug' => 'analytics-design-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $displayHome = BuilderDisplayHome::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'name' => 'Analytics Display', 'status' => 'published']);

        $this->postJson('/api/seeker/organizations/'.$builder->organization_id.'/builder-analytics/events', ['event_type' => 'display_home_view', 'display_home_id' => $displayHome->id, 'home_design_id' => $design->id, 'metadata' => ['source' => 'test']])->assertOk();
        $this->postJson('/api/seeker/organizations/'.$other->organization_id.'/builder-analytics/events', ['event_type' => 'display_home_view', 'display_home_id' => $displayHome->id])->assertStatus(422);

        $this->assertDatabaseHas('builder_analytics_events', ['organization_id' => $builder->organization_id, 'display_home_id' => $displayHome->id, 'event_type' => 'display_home_view']);
        $this->assertSame(1, BuilderAnalyticsEvent::query()->where('organization_id', $builder->organization_id)->where('display_home_id', $displayHome->id)->count());
    }

    public function test_saving_a_home_design_records_builder_analytics(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'Saved Design', 'slug' => 'saved-design-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $seeker = User::query()->where('email', 'olivia.parker@example.com')->firstOrFail();
        Sanctum::actingAs($seeker, ['seeker']);

        $this->postJson('/api/seeker/favorites', ['type' => 'home_design', 'target_id' => $design->id])->assertCreated();

        $this->assertDatabaseHas('builder_analytics_events', ['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'event_type' => 'home_design_save', 'user_id' => $seeker->id]);
    }

    public function test_builder_analytics_returns_recorded_rankings_and_evidence_based_insights(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'Popular Design', 'slug' => 'popular-design-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $facade = HomeDesignFacade::create(['home_design_id' => $design->id, 'name' => 'Popular Facade', 'status' => 'active']);
        $option = HomeDesignInteriorOption::create(['home_design_id' => $design->id, 'category' => 'Kitchen', 'name' => 'Popular Option', 'status' => 'active']);
        for ($index = 0; $index < 5; $index++) {
            BuilderAnalyticsEvent::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'event_type' => 'home_design_view', 'occurred_at' => now()]);
        }
        BuilderAnalyticsEvent::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'event_type' => 'facade_selected', 'metadata' => ['facade_id' => $facade->id], 'occurred_at' => now()]);
        BuilderAnalyticsEvent::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'event_type' => 'interior_option_selected', 'metadata' => ['interior_option_id' => $option->id], 'occurred_at' => now()]);

        Sanctum::actingAs($builder, ['*']);
        $this->getJson('/api/admin/builder-analytics')
            ->assertOk()
            ->assertJsonPath('data.popular_designs.0.name', 'Popular Design')
            ->assertJsonPath('data.popular_designs.0.views', 5)
            ->assertJsonPath('data.popular_facades.0.name', 'Popular Facade')
            ->assertJsonPath('data.popular_interior_options.0.name', 'Popular Option')
            ->assertJsonPath('data.series.0.design_views', 5)
            ->assertJsonPath('data.insights.0.type', 'popular_design');
    }

    public function test_public_home_design_search_supports_builder_lot_customisation_and_popularity_filters(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Wide Coastal Design',
            'slug' => 'wide-coastal-search-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
            'service_areas' => ['VIC'],
            'specifications' => ['minimum_lot_width' => 12, 'minimum_lot_depth' => 30, 'bedrooms' => 4],
        ]);
        HomeDesignFacade::create(['home_design_id' => $design->id, 'name' => 'Coastal Facade', 'status' => 'active']);
        for ($index = 0; $index < 3; $index++) {
            BuilderAnalyticsEvent::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'event_type' => 'home_design_view', 'occurred_at' => now()]);
        }

        $this->getJson('/api/seeker/home-designs?builder_id=' . $builder->organization_id . '&state=VIC&min_lot_width=10&has_customisations=1&sort=most_viewed')
            ->assertOk()
            ->assertJsonPath('data.0.id', $design->id)
            ->assertJsonPath('data.0.name', 'Wide Coastal Design');

        $this->getJson('/api/seeker/home-designs/' . $design->slug)
            ->assertOk()
            ->assertJsonPath('data.id', $design->id)
            ->assertJsonPath('data.slug', $design->slug);

        $displayHome = BuilderDisplayHome::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Wide Coastal Display',
            'slug' => 'wide-coastal-display-test',
            'status' => 'published',
        ]);
        $package = BuilderHouseLandPackage::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Wide Coastal Package',
            'slug' => 'wide-coastal-package-test',
            'status' => 'published',
        ]);
        $this->getJson('/api/seeker/display-homes/' . $displayHome->slug)->assertOk()->assertJsonPath('data.id', $displayHome->id);
        $this->getJson('/api/seeker/house-land-packages/' . $package->slug)->assertOk()->assertJsonPath('data.id', $package->id);
        $this->getJson('/api/seeker/home-designs/' . $design->slug)
            ->assertOk()
            ->assertJsonPath('data.display_homes.0.slug', $displayHome->slug)
            ->assertJsonPath('data.house_land_packages.0.slug', $package->slug);
    }

    public function test_unpublished_builder_profiles_are_hidden_from_public_catalogue_endpoints(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Hidden Builder Design',
            'slug' => 'hidden-builder-design-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);
        $displayHome = BuilderDisplayHome::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Hidden Builder Display',
            'slug' => 'hidden-builder-display-test',
            'status' => 'published',
        ]);
        $package = BuilderHouseLandPackage::create([
            'organization_id' => $builder->organization_id,
            'home_design_id' => $design->id,
            'name' => 'Hidden Builder Package',
            'slug' => 'hidden-builder-package-test',
            'status' => 'published',
        ]);
        $project = BuilderProject::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Hidden Builder Project',
            'project_type' => 'Residential development',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);
        BuilderProfile::create([
            'organization_id' => $builder->organization_id,
            'verification_status' => 'pending',
            'is_published' => false,
        ]);

        $this->getJson('/api/seeker/home-designs?builder_id='.$builder->organization_id)
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson('/api/seeker/display-homes')->assertOk()->assertJsonMissing(['id' => $displayHome->id]);
        $this->getJson('/api/seeker/house-land-packages')->assertOk()->assertJsonMissing(['id' => $package->id]);
        $this->getJson('/api/seeker/organizations/'.$builder->organization_id)->assertNotFound();
        $this->getJson('/api/seeker/organizations/'.$builder->organization_id.'/builder-projects')->assertNotFound();
        $this->getJson('/api/seeker/builder-projects/'.$project->id)->assertNotFound();
        $this->postJson('/api/seeker/builder-enquiries', [
            'organization_id' => $builder->organization_id,
            'name' => 'Hidden Builder Lead',
            'email' => 'hidden-builder-lead@example.test',
        ])->assertNotFound();
        $this->postJson('/api/seeker/organizations/'.$builder->organization_id.'/builder-analytics/events', [
            'event_type' => 'builder_profile_view',
        ])->assertNotFound();
        $this->getJson('/api/seeker/home-designs/'.$design->slug)->assertNotFound();
        $this->getJson('/api/seeker/display-homes/'.$displayHome->slug)->assertNotFound();
        $this->getJson('/api/seeker/house-land-packages/'.$package->slug)->assertNotFound();

        $profile = BuilderProfile::query()->where('organization_id', $builder->organization_id)->firstOrFail();
        $profile->update(['is_published' => true]);

        $this->getJson('/api/seeker/home-designs/'.$design->slug)->assertOk()->assertJsonPath('data.id', $design->id);
        $this->getJson('/api/seeker/display-homes/'.$displayHome->slug)->assertOk()->assertJsonPath('data.id', $displayHome->id);
        $this->getJson('/api/seeker/house-land-packages/'.$package->slug)->assertOk()->assertJsonPath('data.id', $package->id);
    }

    public function test_home_design_documents_keep_a_public_category(): void
    {
        $this->seed();
        Storage::fake('public');
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Document Category Design',
            'slug' => 'document-category-design-test',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);

        Sanctum::actingAs($builder, ['*']);
        $this->post('/api/admin/home-designs/' . $design->id . '/media', [
            'documents' => [UploadedFile::fake()->create('inclusions.pdf', 10, 'application/pdf')],
            'document_category' => 'standard_inclusions',
        ])->assertOk();

        $this->assertSame('standard_inclusions', $design->fresh()->media()->firstOrFail()->document_category);
        $this->getJson('/api/seeker/home-designs/' . $design->slug)
            ->assertOk()
            ->assertJsonPath('data.documents.0.category', 'standard_inclusions');
    }

    public function test_catalogue_publication_actions_keep_approval_history(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $displayHome = BuilderDisplayHome::create(['organization_id' => $builder->organization_id, 'name' => 'Approval Display', 'slug' => 'approval-display-test', 'status' => 'draft']);
        $package = BuilderHouseLandPackage::create(['organization_id' => $builder->organization_id, 'name' => 'Approval Package', 'slug' => 'approval-package-test', 'status' => 'draft']);

        Sanctum::actingAs($builder, ['*']);
        $this->patchJson('/api/admin/display-homes/' . $displayHome->id . '/publish')->assertOk();
        $this->patchJson('/api/admin/house-land-packages/' . $package->id . '/publish')->assertOk();

        $this->assertDatabaseHas('builder_catalogue_approval_events', ['catalogue_type' => BuilderDisplayHome::class, 'catalogue_id' => $displayHome->id, 'action' => 'published', 'from_status' => 'draft', 'to_status' => 'published']);
        $this->assertDatabaseHas('builder_catalogue_approval_events', ['catalogue_type' => BuilderHouseLandPackage::class, 'catalogue_id' => $package->id, 'action' => 'published', 'from_status' => 'draft', 'to_status' => 'published']);
    }

    public function test_super_admin_can_reject_catalogue_records_with_a_reason(): void
    {
        $this->seed();
        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $displayHome = BuilderDisplayHome::create(['organization_id' => $builder->organization_id, 'name' => 'Rejected Display', 'slug' => 'rejected-display-test', 'status' => 'pending_review']);
        $package = BuilderHouseLandPackage::create(['organization_id' => $builder->organization_id, 'name' => 'Rejected Package', 'slug' => 'rejected-package-test', 'status' => 'pending_review']);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->patchJson('/api/super-admin/display-homes/' . $displayHome->id . '/reject', ['rejection_reason' => 'Please provide opening hours.'])->assertOk();
        $this->patchJson('/api/super-admin/house-land-packages/' . $package->id . '/reject', ['rejection_reason' => 'Please confirm land availability.'])->assertOk();

        $this->assertDatabaseHas('builder_display_homes', ['id' => $displayHome->id, 'status' => 'rejected']);
        $this->assertDatabaseHas('builder_house_land_packages', ['id' => $package->id, 'status' => 'rejected']);
        $this->assertDatabaseHas('builder_catalogue_approval_events', ['catalogue_id' => $displayHome->id, 'action' => 'rejected', 'reason' => 'Please provide opening hours.']);
        $this->assertDatabaseHas('builder_catalogue_approval_events', ['catalogue_id' => $package->id, 'action' => 'rejected', 'reason' => 'Please confirm land availability.']);
    }

    public function test_builder_profile_review_keeps_approval_history_and_rejection_reason(): void
    {
        $this->seed();
        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $profile = BuilderProfile::create([
            'organization_id' => $builder->organization_id,
            'verification_status' => 'pending',
            'is_published' => false,
        ]);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->patchJson('/api/super-admin/builder-profiles/'.$profile->id.'/approve')->assertOk();
        $this->patchJson('/api/super-admin/builder-profiles/'.$profile->id.'/reject', ['rejection_reason' => 'Please add licence details.'])->assertOk();

        $this->assertDatabaseHas('builder_profile_approval_events', ['builder_profile_id' => $profile->id, 'action' => 'approved', 'to_status' => 'verified']);
        $this->assertDatabaseHas('builder_profile_approval_events', ['builder_profile_id' => $profile->id, 'action' => 'rejected', 'reason' => 'Please add licence details.']);
    }

    public function test_builder_can_duplicate_a_design_as_a_draft_with_remapped_children(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create(['organization_id' => $builder->organization_id, 'created_by' => $builder->id, 'name' => 'Duplicate Source', 'slug' => 'duplicate-source-test', 'status' => PropertyWorkflow::STATUS_PUBLISHED]);
        $variant = HomeDesignVariant::create(['home_design_id' => $design->id, 'name' => 'Standard', 'status' => 'active']);
        $facade = HomeDesignFacade::create(['home_design_id' => $design->id, 'name' => 'Front', 'status' => 'active', 'variant_ids' => [$variant->id]]);

        Sanctum::actingAs($builder, ['*']);
        $response = $this->postJson('/api/admin/home-designs/'.$design->id.'/duplicate')->assertCreated();
        $copyId = $response->json('data.id');
        $copy = HomeDesign::query()->with(['variants', 'facades'])->findOrFail($copyId);

        $this->assertSame('draft', $copy->status);
        $this->assertNotSame($design->id, $copy->id);
        $this->assertSame('Standard', $copy->variants->first()->name);
        $this->assertNotSame($variant->id, $copy->variants->first()->id);
        $this->assertSame([$copy->variants->first()->id], $copy->facades->first()->variant_ids);
        $this->assertNotSame($facade->id, $copy->facades->first()->id);
    }

    public function test_editing_a_design_preserves_linked_child_ids_and_archives_removed_options(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Linked Design',
            'slug' => 'linked-design-test',
            'status' => PropertyWorkflow::STATUS_DRAFT,
        ]);
        $variant = HomeDesignVariant::create(['home_design_id' => $design->id, 'name' => 'Existing Variant', 'status' => 'active']);
        $removedVariant = HomeDesignVariant::create(['home_design_id' => $design->id, 'name' => 'Removed Variant', 'status' => 'active']);
        $facade = HomeDesignFacade::create(['home_design_id' => $design->id, 'name' => 'Existing Facade', 'status' => 'active', 'variant_ids' => [$variant->id]]);
        $option = HomeDesignInteriorOption::create(['home_design_id' => $design->id, 'category' => 'Kitchen', 'name' => 'Existing Option', 'status' => 'active', 'variant_ids' => [$variant->id]]);
        $displayHome = BuilderDisplayHome::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'variant_id' => $variant->id, 'name' => 'Linked Display', 'status' => 'draft']);
        $package = BuilderHouseLandPackage::create(['organization_id' => $builder->organization_id, 'home_design_id' => $design->id, 'variant_id' => $variant->id, 'name' => 'Linked Package', 'slug' => 'linked-package-test', 'status' => 'draft']);

        Sanctum::actingAs($builder, ['*']);
        $this->putJson('/api/admin/home-designs/' . $design->id, [
            'name' => 'Linked Design Updated',
            'variants' => [['id' => $variant->id, 'name' => 'Existing Variant Updated', 'status' => 'active']],
            'facades' => [['id' => $facade->id, 'name' => 'Existing Facade Updated', 'status' => 'active', 'variant_ids' => [$variant->id]]],
            'interior_options' => [['id' => $option->id, 'category' => 'Kitchen', 'name' => 'Existing Option Updated', 'status' => 'active', 'variant_ids' => [$variant->id]]],
        ])->assertOk();

        $this->assertDatabaseHas('home_design_variants', ['id' => $variant->id, 'name' => 'Existing Variant Updated', 'status' => 'active']);
        $this->assertDatabaseHas('home_design_variants', ['id' => $removedVariant->id, 'status' => 'archived']);
        $this->assertDatabaseHas('home_design_facades', ['id' => $facade->id, 'name' => 'Existing Facade Updated']);
        $this->assertDatabaseHas('home_design_interior_options', ['id' => $option->id, 'name' => 'Existing Option Updated']);
        $this->assertDatabaseHas('builder_display_homes', ['id' => $displayHome->id, 'variant_id' => $variant->id]);
        $this->assertDatabaseHas('builder_house_land_packages', ['id' => $package->id, 'variant_id' => $variant->id]);
    }

    public function test_builder_enquiries_support_tenant_scoped_filters_and_csv_export(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        BuilderEnquiry::create(['organization_id' => $builder->organization_id, 'name' => 'Matching Buyer', 'email' => 'matching@example.test', 'enquiry_type' => 'home_design', 'status' => 'new']);
        BuilderEnquiry::create(['organization_id' => $builder->organization_id, 'name' => 'Closed Buyer', 'email' => 'closed@example.test', 'enquiry_type' => 'general_builder', 'status' => 'closed']);

        Sanctum::actingAs($builder, ['*']);
        $this->getJson('/api/admin/builder-enquiries?status=new&enquiry_type=home_design&search=Matching')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.name', 'Matching Buyer');

        $this->get('/api/admin/builder-enquiries/export?status=new')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_builder_enquiry_communications_are_tenant_scoped_and_returned_in_history(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $other = User::query()->where('email', 'realestate@demo.briksy.com')->firstOrFail();
        $enquiry = BuilderEnquiry::create([
            'organization_id' => $builder->organization_id,
            'name' => 'Communication Buyer',
            'email' => 'communication@example.test',
            'enquiry_type' => 'general_builder',
            'status' => 'new',
        ]);

        Sanctum::actingAs($other, ['*']);
        $this->postJson('/api/admin/builder-enquiries/'.$enquiry->id.'/communications', [
            'channel' => 'email',
            'direction' => 'outbound',
            'body' => 'This must be rejected for another organisation.',
        ])->assertForbidden();

        Sanctum::actingAs($builder, ['*']);
        $this->postJson('/api/admin/builder-enquiries/'.$enquiry->id.'/communications', [
            'channel' => 'phone',
            'direction' => 'inbound',
            'subject' => 'Initial call',
            'body' => 'Customer confirmed a consultation request.',
        ])->assertCreated()->assertJsonPath('data.channel', 'phone');

        $this->getJson('/api/admin/builder-enquiries')->assertOk()->assertJsonPath('data.data.0.communications.0.body', 'Customer confirmed a consultation request.');
        $this->assertDatabaseHas('builder_enquiry_communications', ['builder_enquiry_id' => $enquiry->id, 'channel' => 'phone', 'direction' => 'inbound']);
    }

    public function test_due_builder_follow_up_reminder_is_sent_once_to_assigned_staff(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $builder->notifications()->delete();
        $enquiry = BuilderEnquiry::create([
            'organization_id' => $builder->organization_id,
            'assigned_to' => $builder->id,
            'name' => 'Follow-up Buyer',
            'email' => 'follow-up@example.test',
            'enquiry_type' => 'request_quotation',
            'status' => 'contacted',
            'follow_up_at' => now()->subMinute(),
        ]);

        Artisan::call('briksy:send-builder-follow-up-reminders');
        Artisan::call('briksy:send-builder-follow-up-reminders');

        $notifications = DB::table('notifications')
            ->where('notifiable_id', $builder->id)
            ->get()
            ->filter(fn ($notification): bool => data_get(json_decode($notification->data, true), 'type') === 'builder_enquiry_follow_up_due');
        $this->assertCount(1, $notifications);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $builder->id]);
        $this->assertDatabaseHas('builder_enquiries', ['id' => $enquiry->id, 'status' => 'contacted']);
    }

    public function test_builder_catalogue_features_use_legacy_project_plan_entitlements(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $entitlements = app(PlanCapabilityResolver::class)->resolved($builder);

        $this->assertTrue($entitlements['features']['home_designs']['enabled']);
        $this->assertTrue($entitlements['features']['display_homes']['enabled']);
        $this->assertTrue($entitlements['features']['house_land_packages']['enabled']);
        $this->assertSame($entitlements['limits']['projects'], $entitlements['limits']['home_designs']);
        $this->assertSame($entitlements['limits']['projects'], $entitlements['limits']['display_homes']);
        $this->assertSame($entitlements['limits']['projects'], $entitlements['limits']['house_land_packages']);
    }

    public function test_configured_design_variant_limit_is_enforced_server_side(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $plan = $builder->organization->plan;
        $plan->update(['features' => array_merge($plan->features ?? [], [['name' => 'Design Variants', 'enabled' => true, 'value' => 1]])]);
        $builder->refresh();
        Sanctum::actingAs($builder, ['*']);

        $this->postJson('/api/admin/home-designs', [
            'name' => 'Variant Limited Design',
            'slug' => 'variant-limited-design-test',
            'variants' => [
                ['name' => 'Compact'],
                ['name' => 'Family'],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'PLAN_VARIANT_LIMIT_REACHED');
    }

    public function test_legacy_builder_project_audit_clones_media_and_reels_without_mutating_the_source(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $project = BuilderProject::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Legacy Coastal Home Design',
            'project_type' => 'home design',
            'description' => 'Legacy design content.',
            'status' => PropertyWorkflow::STATUS_PUBLISHED,
        ]);
        $media = Media::create(['builder_project_id' => $project->id, 'file_url' => 'storage/legacy.jpg', 'media_type' => 'image', 'is_primary' => true, 'sort_order' => 1]);
        $reel = MarketingReel::create(['organization_id' => $builder->organization_id, 'model_type' => BuilderProject::class, 'model_id' => $project->id, 'file_url' => 'storage/legacy.mp4', 'sort_order' => 1]);

        Artisan::call('briksy:builder-project-audit', ['--organization' => $builder->organization_id, '--apply' => true, '--json' => true]);

        $design = HomeDesign::query()->where('reference', 'legacy-project:' . $project->id)->firstOrFail();
        $this->assertSame('draft', $design->status);
        $this->assertDatabaseHas('property_listing_media', ['id' => $media->id, 'builder_project_id' => $project->id, 'home_design_id' => null]);
        $this->assertDatabaseHas('property_listing_media', ['builder_project_id' => null, 'home_design_id' => $design->id, 'file_url' => 'storage/legacy.jpg']);
        $this->assertDatabaseHas('marketing_reels', ['id' => $reel->id, 'model_type' => BuilderProject::class, 'model_id' => $project->id]);
        $this->assertDatabaseHas('marketing_reels', ['model_type' => HomeDesign::class, 'model_id' => $design->id, 'file_url' => 'storage/legacy.mp4']);

        Artisan::call('briksy:builder-project-audit', ['--organization' => $builder->organization_id, '--apply' => true, '--json' => true]);
        $this->assertSame(1, HomeDesign::query()->where('reference', 'legacy-project:' . $project->id)->count());
    }

    public function test_home_design_review_actions_keep_an_immutable_approval_history(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();
        $design = HomeDesign::create([
            'organization_id' => $builder->organization_id,
            'created_by' => $builder->id,
            'name' => 'Reviewable Design',
            'slug' => 'reviewable-design-history-test',
            'status' => PropertyWorkflow::STATUS_PENDING_REVIEW,
        ]);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->patchJson('/api/super-admin/home-designs/'.$design->id.'/reject', ['rejection_reason' => 'Please add the missing floorplan.'])->assertOk();
        $this->patchJson('/api/super-admin/home-designs/'.$design->id.'/approve')->assertOk();

        $events = HomeDesignApprovalEvent::query()->where('home_design_id', $design->id)->orderBy('created_at')->get();
        $this->assertCount(2, $events);
        $this->assertSame('rejected', $events[0]->action);
        $this->assertSame('Please add the missing floorplan.', $events[0]->reason);
        $this->assertSame('approved', $events[1]->action);
        $this->assertSame(PropertyWorkflow::STATUS_REJECTED, $events[1]->from_status);
    }

    public function test_super_admin_can_manage_inclusion_packages_for_a_builder(): void
    {
        $this->seed();
        $builder = User::query()->where('email', 'builder@demo.briksy.com')->firstOrFail();
        $superAdmin = User::query()->where('email', 'superadmin@brisky.example')->firstOrFail();

        Sanctum::actingAs($superAdmin, ['*']);
        $response = $this->postJson('/api/super-admin/inclusion-packages', [
            'organization_id' => $builder->organization_id,
            'name' => 'Premium inclusions',
            'type' => 'upgrade',
            'price' => 12500,
        ])->assertCreated();

        $packageId = $response->json('data.id');
        $this->getJson('/api/super-admin/inclusion-packages?organization_id=' . $builder->organization_id)
            ->assertOk()
            ->assertJsonPath('data.data.0.organization_id', $builder->organization_id);
        $this->patchJson('/api/super-admin/inclusion-packages/' . $packageId . '/archive')->assertOk();
        $this->assertDatabaseHas('inclusion_packages', ['id' => $packageId, 'status' => 'archived']);
    }
}
