<?php

namespace Database\Seeders;

use App\Models\AgentProfile;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PropertyListing;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Guarded, deterministic fixtures for local Playwright runs only. */
class BriksyE2ETestSeeder extends Seeder
{
    public function run(): void
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        abort_unless(in_array((string) app()->environment(), ['testing', 'e2e'], true) || str_contains(strtolower($database), 'e2e'), 500, 'Refusing to seed E2E fixtures outside an isolated E2E environment.');

        $this->call(DatabaseSeeder::class);
        $agentType = OrganizationType::query()->where('slug', 'real-estate-agent')->where('is_active', true)->firstOrFail();
        $primary = Organization::query()->where('slug', 'harborview-realty')->firstOrFail();
        $secondary = Organization::query()->where('slug', 'coastline-realty')->firstOrFail();
        $password = (string) env('E2E_TEST_PASSWORD');
        abort_unless($password !== '', 500, 'Set E2E_TEST_PASSWORD outside source control before seeding.');

        $accounts = [];
        foreach ([[$primary, 'a', 'published'], [$primary, 'b', 'pending_review'], [$primary, 'nonagent', null], [$secondary, 'secondary', 'published']] as [$organization, $key, $status]) {
            $user = User::withTrashed()->updateOrCreate(['email' => "e2e-{$key}@local.test"], ['name' => "E2E Agent {$key}", 'display_name' => "E2E Agent {$key}", 'password_hash' => $password, 'organization_id' => $organization->id, 'email_verified_at' => now(), 'deleted_at' => null]);
            $role = Role::query()->where('name', 'admin_staff')->firstOrFail();
            $user->roles()->syncWithoutDetaching([$role->id => ['id' => (string) Str::uuid(), 'organization_id' => $organization->id, 'created_at' => now(), 'updated_at' => now()]]);
            $accounts[$key] = ['email' => $user->email, 'organization_id' => $organization->id];
            if (!$status) continue;
            $profile = AgentProfile::updateOrCreate(['slug' => "e2e-agent-{$key}"], ['organization_id' => $organization->id, 'user_id' => $user->id, 'agent_type_id' => $agentType->id, 'display_name' => "E2E Agent {$key}", 'designation' => 'Real Estate Agent', 'tagline' => 'E2E professional profile', 'biography' => 'Test-only biography.', 'specialisations' => ['Residential sales'], 'service_areas' => ['Sydney'], 'languages' => ['English'], 'professional_email' => $user->email, 'professional_phone' => '+61400000000', 'status' => $status, 'is_visible' => $status === 'published', 'submitted_at' => $status === 'pending_review' ? now() : null, 'published_at' => $status === 'published' ? now() : null]);
            $path = "e2e/{$profile->id}.png";
            Storage::disk('public')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
            $profile->media()->updateOrCreate(['media_type' => 'agent_photo'], ['file_url' => $path, 'is_primary' => true, 'sort_order' => 1]);
        }
        $published = AgentProfile::query()->where('slug', 'e2e-agent-a')->firstOrFail();
        $property = PropertyListing::query()->where('org_id', $primary->id)->whereIn('status', ['Published', 'Approved'])->firstOrFail();
        $published->properties()->sync([$property->id]);
        Storage::disk('local')->put('e2e/fixtures.json', json_encode(['accounts' => $accounts, 'primary_organization_slug' => $primary->slug, 'secondary_organization_slug' => $secondary->slug, 'agent_slug' => $published->slug, 'property_id' => $property->id], JSON_PRETTY_PRINT));
    }
}
