<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminOrganizationDetailScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Sanctum::actingAs(
            User::query()->where('email', 'superadmin@brisky.example')->firstOrFail(),
            ['super_admin'],
        );
    }

    public function test_organization_enquiries_are_scoped_and_remain_scoped_through_search_and_pagination(): void
    {
        [$selected, $other] = Organization::query()->limit(2)->get();

        Inquiry::create([
            'organization_id' => $selected->id,
            'reference_no' => 'SCOPE-SELECTED-1',
            'subject' => 'Scope selected enquiry',
            'message' => 'Selected organization record',
            'seeker_name' => 'Selected buyer',
            'status' => 'new',
            'lead_source' => 'direct',
        ]);
        Inquiry::create([
            'organization_id' => $other->id,
            'reference_no' => 'SCOPE-OTHER-1',
            'subject' => 'Scope other enquiry',
            'message' => 'Unrelated organization record',
            'seeker_name' => 'Other buyer',
            'status' => 'new',
            'lead_source' => 'direct',
        ]);

        $query = http_build_query([
            'per_page' => 1,
            'search' => 'Scope',
            'sort' => 'reference_no',
            'direction' => 'asc',
            'filter' => ['organization_id' => $selected->id],
        ]);

        $this->getJson('/api/super-admin/inquiries?'.$query)
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.reference_no', 'SCOPE-SELECTED-1')
            ->assertJsonPath('data.0.organization_id', $selected->id);
    }

    public function test_organization_detail_summary_uses_real_related_values_without_fabricated_offices_or_tickets(): void
    {
        $organization = Organization::query()->firstOrFail();

        $this->getJson('/api/super-admin/organizations/'.$organization->id)
            ->assertOk()
            ->assertJsonPath('data.id', $organization->id)
            ->assertJsonStructure(['data' => ['enquiries_count', 'recent_enquiries', 'activity_count', 'subscription']])
            ->assertJsonPath('data.office_count', null)
            ->assertJsonPath('data.open_tickets_count', null);
    }

    public function test_logo_link_opens_for_super_admin_even_when_the_business_is_not_public(): void
    {
        Storage::fake('public');
        $organization = Organization::query()->firstOrFail();
        $path = 'organizations/'.$organization->id.'/logo.png';
        Storage::disk('public')->put($path, UploadedFile::fake()->image('logo.png', 20, 20)->getContent());
        $organization->forceFill(['logo_url' => 'storage/'.$path])->save();
        $organization->organizationType->forceFill(['is_active' => false])->save();

        $url = $this->getJson('/api/super-admin/organizations/'.$organization->id)->assertOk()->json('data.logo_url');

        $this->get($url)->assertOk();
        $this->get(strtok($url, '?'))->assertNotFound();
        $this->get(str_replace($organization->id, Organization::query()->whereKeyNot($organization->id)->value('id'), $url))->assertNotFound();
        $this->assertSame('storage/'.$path, $organization->fresh()->logo_url);
    }
}
