<?php

namespace Tests\Feature;

use App\Models\BuilderDisplayHome;
use App\Models\BuilderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesBusinessUsers;
use Tests\TestCase;

class PlanLimitEnforcementTest extends TestCase
{
    use CreatesBusinessUsers;
    use RefreshDatabase;

    public function test_builder_suburbs_and_description_follow_the_limits(): void
    {
        $this->builder(['Service Areas' => 2]);

        $this->putJson('/api/admin/builder-profile', ['service_areas' => ['Ryde', 'Epping', 'Hornsby']])
            ->assertUnprocessable()->assertJsonValidationErrors('service_areas');
        $this->assertSame(0, BuilderProfile::query()->whereNotNull('service_areas')->count());
        $this->putJson('/api/admin/builder-profile', ['service_areas' => ['Ryde', 'Epping'], 'company_description' => str_repeat('a', 2500)])->assertOk();
        $this->putJson('/api/admin/builder-profile', ['company_description' => str_repeat('a', 2501)])
            ->assertUnprocessable()->assertJsonValidationErrors('company_description');
    }

    public function test_unlimited_suburbs_are_not_blocked(): void
    {
        $this->builder(['Service Areas' => null]);
        $this->putJson('/api/admin/builder-profile', ['service_areas' => array_map(fn (int $i): string => "Suburb $i", range(1, 150))])->assertOk();
    }

    public function test_video_length_and_count_are_checked_for_display_homes(): void
    {
        Storage::fake('public');
        $user = $this->builder(['Videos' => 1, 'Images' => 5, 'Display Homes' => 5, 'Video Length (seconds)' => 60]);
        $home = BuilderDisplayHome::query()->create(['organization_id' => $user->organization_id, 'name' => 'Test home', 'slug' => 'test-home', 'status' => 'draft']);
        $url = '/api/admin/display-homes/'.$home->id.'/media';

        $this->post($url, ['videos' => [$this->video(75)]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'PLAN_VIDEO_TOO_LONG');
        $this->post($url, ['videos' => [$this->video(0)]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'VIDEO_LENGTH_UNREADABLE');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->post($url, ['videos' => [$this->video(60.4)]], ['Accept' => 'application/json'])->assertSuccessful();
        $this->post($url, ['videos' => [$this->video(10)]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'PLAN_VIDEO_LIMIT_REACHED');
    }

    public function test_reels_have_their_own_length_limit(): void
    {
        Storage::fake('public');
        $user = $this->businessOwner('buyers_agent', [], ['features' => $this->features(['Reels' => 5, 'Business Profile' => null, 'Reel Length (seconds)' => 60])]);
        Sanctum::actingAs($user, ['admin']);
        $url = '/api/admin/marketing-reels/organization/'.$user->organization_id;

        $this->post($url, ['reels' => [$this->video(90)]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'PLAN_VIDEO_TOO_LONG');
        $this->post($url, ['reels' => [$this->video(45)]], ['Accept' => 'application/json'])->assertCreated();
    }

    private function builder(array $features): User
    {
        $user = $this->businessOwner('builders', [], ['features' => $this->features($features + ['Business Profile' => null, 'Projects' => 5])]);
        Sanctum::actingAs($user, ['admin']);

        return $user;
    }

    private function features(array $values): array
    {
        return array_map(fn (string $name, ?int $value): array => ['name' => $name, 'enabled' => true, 'value' => $value], array_keys($values), $values);
    }

    /** The smallest MP4 that still says how long it is. */
    private function video(float $seconds): UploadedFile
    {
        $mvhd = pack('N5', 0, 0, 0, 1000, (int) ($seconds * 1000)).pack('Nn', 0x00010000, 0x0100).str_repeat("\0", 10)
            .pack('N9', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000).str_repeat("\0", 24).pack('N', 2);
        $box = fn (string $type, string $body): string => pack('N', strlen($body) + 8).$type.$body;

        return UploadedFile::fake()->createWithContent('clip.mp4', $box('ftyp', 'isom'.pack('N', 512).'isomiso2mp41').$box('moov', $box('mvhd', $mvhd)).$box('mdat', str_repeat("\0", 64)))->mimeType('video/mp4');
    }
}
