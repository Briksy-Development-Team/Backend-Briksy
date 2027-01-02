<?php

namespace Tests\Feature;

use App\Models\AgentProfile;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PlatformNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesBusinessUsers;
use Tests\Support\UsesMysqlDatabase;
use Tests\TestCase;

class AgentProfilePublishingTest extends TestCase
{
    use CreatesBusinessUsers;
    use UsesMysqlDatabase;

    private const COMPLETE = [
        'display_name' => 'Sam', 'designation' => 'Agent', 'tagline' => 'Hello', 'short_introduction' => 'Intro', 'biography' => 'About',
        'specialisations' => ['Apartments'], 'service_areas' => ['Ryde'], 'professional_email' => 'sam@example.test', 'professional_phone' => '0412345678',
    ];

    private User $owner;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->owner = $this->businessOwner('builders', ['Projects', 'Staff']);
        $this->superAdmin = User::query()->create(['name' => 'Root', 'email' => 'root@example.test', 'password_hash' => 'Correct1!']);
        $role = Role::query()->firstOrCreate(['name' => 'super_admin'], ['scope' => 'global', 'is_system' => true]);
        $this->superAdmin->roles()->attach($role->id, ['id' => (string) Str::uuid()]);
        Sanctum::actingAs($this->owner);
    }

    public function test_profile_goes_live_on_save_once_it_is_complete(): void
    {
        $id = $this->createProfile();
        $this->assertSame('draft', AgentProfile::query()->findOrFail($id)->status);

        $this->patchJson("/api/admin/agent-profiles/{$id}", ['tagline' => 'Hello'])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->patchJson("/api/admin/agent-profiles/{$id}", self::COMPLETE)->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertTrue(AgentProfile::query()->publiclyVisible()->whereKey($id)->exists());
    }

    public function test_business_cannot_choose_its_own_status_or_ask_for_approval(): void
    {
        $id = $this->createProfile(['status' => 'published']);
        $this->assertSame('draft', AgentProfile::query()->findOrFail($id)->status);
        $this->postJson("/api/admin/agent-profiles/{$id}/submit")->assertNotFound();
        $this->postJson("/api/admin/agent-profiles/{$id}/review", ['status' => 'published'])->assertNotFound();
        $this->patchJson("/api/super-admin/agent-profiles/{$id}/revoke")->assertForbidden();
    }

    public function test_only_a_super_admin_can_undo_a_revoked_profile(): void
    {
        $id = $this->createProfile();
        $this->patchJson("/api/admin/agent-profiles/{$id}", self::COMPLETE)->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/super-admin/agent-profiles/{$id}/revoke", ['reason' => 'Fake licence'])->assertOk()->assertJsonPath('data.status', 'suspended');
        Notification::assertSentTo($this->owner, PlatformNotification::class, fn ($sent): bool => str_contains($sent->toDatabase($this->owner)['message'], 'Fake licence'));

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/agent-profiles/{$id}", self::COMPLETE)->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->patchJson("/api/admin/agent-profiles/{$id}/archive")->assertStatus(422);
        $this->patchJson("/api/admin/agent-profiles/{$id}/restore")->assertStatus(422);
        $this->assertFalse(AgentProfile::query()->publiclyVisible()->whereKey($id)->exists());

        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/super-admin/agent-profiles/{$id}/reinstate")->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertTrue(AgentProfile::query()->publiclyVisible()->whereKey($id)->exists());
    }

    public function test_archived_profile_goes_live_again_when_restored(): void
    {
        $id = $this->createProfile();
        $this->patchJson("/api/admin/agent-profiles/{$id}", self::COMPLETE)->assertOk();
        $this->patchJson("/api/admin/agent-profiles/{$id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->patchJson("/api/admin/agent-profiles/{$id}", ['tagline' => 'New'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->patchJson("/api/admin/agent-profiles/{$id}/restore")->assertOk()->assertJsonPath('data.status', 'published');
    }

    private function createProfile(array $extra = []): string
    {
        return $this->postJson('/api/admin/agent-profiles', ['user_id' => $this->owner->id, ...$extra])->assertCreated()->json('data.id');
    }
}
