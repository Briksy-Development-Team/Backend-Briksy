<?php

namespace Tests\Feature;

use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesBusinessUsers;
use Tests\Support\UsesMysqlDatabase;
use Tests\TestCase;

class BuilderCatalogueFormTest extends TestCase
{
    use CreatesBusinessUsers;
    use UsesMysqlDatabase;

    private User $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = $this->businessOwner('builders', ['Projects', 'Display Homes', 'House & Land Packages', 'Home Designs', 'Images', 'Videos']);
        Sanctum::actingAs($this->builder);
    }

    public function test_package_prices_are_saved_and_listed(): void
    {
        $id = $this->postJson('/api/admin/house-land-packages', ['name' => 'Lot 1', 'land_price' => 300000, 'house_price' => 250000.5, 'total_price' => 550000.5])
            ->assertCreated()->json('data.id');

        $this->getJson('/api/admin/house-land-packages')->assertOk()
            ->assertJsonPath('data.data.0.land_price', '300000.00')
            ->assertJsonPath('data.data.0.house_price', '250000.50')
            ->assertJsonPath('data.data.0.total_price', '550000.50')
            ->assertJsonPath('data.data.0.pricing_status', 'fixed');

        $this->putJson("/api/admin/house-land-packages/{$id}", ['name' => 'Lot 1', 'total_price' => 560000, 'pricing_status' => 'contact_builder'])->assertOk();
        $this->assertSame('560000.00', BuilderHouseLandPackage::query()->findOrFail($id)->total_price);
    }

    public function test_hidden_package_price_is_not_public(): void
    {
        $package = BuilderHouseLandPackage::query()->create(['organization_id' => $this->builder->organization_id, 'name' => 'Lot 2', 'slug' => 'lot-2', 'total_price' => 550000, 'pricing_status' => 'contact_builder', 'availability_status' => 'available', 'status' => 'published']);
        $this->builder->organization->organizationType->update(['capability_profile' => 'builder']);

        $response = $this->getJson('/api/seeker/house-land-packages');
        $response->assertOk();
        $this->assertStringContainsString($package->id, $response->getContent());
        $this->assertStringNotContainsString('550000', $response->getContent());
    }

    public function test_owner_can_see_an_uploaded_photo_on_a_draft(): void
    {
        Storage::fake('public');
        $home = $this->displayHome();
        $this->post("/api/admin/display-homes/{$home->id}/media", ['images' => [UploadedFile::fake()->image('front.png')]], ['Accept' => 'application/json'])->assertOk();

        $media = $this->getJson("/api/admin/display-homes/{$home->id}")->assertOk()->json('data.media.0');

        $this->get($media['url'])->assertOk();
        $this->get('/api/media/'.$media['id'])->assertNotFound();
        $this->get($media['url'].'0')->assertNotFound();
    }

    private function displayHome(): BuilderDisplayHome
    {
        return BuilderDisplayHome::query()->create(['organization_id' => $this->builder->organization_id, 'name' => 'Home', 'slug' => 'home', 'status' => 'draft']);
    }
}
