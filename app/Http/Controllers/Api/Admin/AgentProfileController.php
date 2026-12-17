<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\AgentProfileRequest;
use App\Http\Resources\AgentProfileResource;
use App\Models\AgentProfile;
use App\Models\OrganizationType;
use App\Models\User;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Models\AgentProfileEvent;
use App\Models\Media;
use App\Models\PropertyListing;
use App\Services\PublicMediaEntitlementService;

class AgentProfileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AgentProfile::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['user', 'agentType', 'organization', 'media'])
            ->withCount('properties');

        ApiQueryBuilder::applySearch($query, $request->string('search')->toString(), ['display_name', 'designation']);
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        elseif (!$request->boolean('include_archived')) $query->where('status', '!=', 'archived');

        $profiles = $query->latest()->paginate(ApiQueryBuilder::normalizePerPage($request->integer('per_page'), 20, 100));
        return $this->paginated(AgentProfileResource::collection($profiles), $profiles, 'Agent profiles retrieved successfully.');
    }

    public function show(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertSameOrganization($request, $agentProfile);
        return $this->success(new AgentProfileResource($agentProfile->load(['user', 'agentType', 'organization', 'media'])->loadCount('properties')));
    }

    public function store(AgentProfileRequest $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;
        $user = User::query()->where('organization_id', $organizationId)->findOrFail($request->string('user_id')->toString());
        abort_unless($user->hasAnyRole(['admin', 'admin_staff']), 422, 'The selected user is not an organisation staff member.');
        $agentType = $this->agentType();
        abort_if(AgentProfile::query()->where('organization_id', $organizationId)->where('user_id', $user->id)->exists(), 422, 'This staff member already has an agent profile.');

        $data = $request->validated();
        $data['organization_id'] = $organizationId;
        $data['user_id'] = $user->id;
        $data['agent_type_id'] = $agentType->id;
        $data['slug'] = $this->uniqueSlug($data['display_name'] ?? $user->display_name ?? $user->name);
        $profile = AgentProfile::create($data);

        return $this->created(new AgentProfileResource($profile->load(['user', 'agentType', 'organization'])), 'Agent profile created successfully.');
    }

    public function update(AgentProfileRequest $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        $data = $request->validated();
        unset($data['user_id'], $data['status'], $data['is_visible']);
        $agentProfile->update($data);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])), 'Agent profile updated successfully.');
    }

    public function properties(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        return $this->success($agentProfile->properties()->select('property_listings.id', 'property_listings.title', 'property_listings.status')->get());
    }

    public function assignProperties(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);
        $this->assertSameOrganization($request, $agentProfile);
        $data = $request->validate(['property_ids' => ['array'], 'property_ids.*' => ['uuid', 'distinct']]);
        $ids = $data['property_ids'] ?? [];
        $validIds = PropertyListing::query()->where('org_id', $agentProfile->organization_id)->whereIn('id', $ids)->pluck('id')->all();
        abort_unless(count($validIds) === count($ids), 422, 'Every selected property must belong to this organisation.');
        $agentProfile->properties()->sync($validIds);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])->loadCount('properties')), 'Agent property assignments updated.');
    }

    public function submit(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        $from = $agentProfile->status;
        // Agent profiles do not require Super Admin approval. Super Admin retains
        // moderation controls and can suspend or unpublish a profile at any time.
        $agentProfile->update(['status' => 'published', 'submitted_at' => now(), 'published_at' => $agentProfile->published_at ?? now(), 'is_visible' => true]);
        $this->event($agentProfile, $request, 'published', $from, 'published');
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])), 'Agent profile published successfully.');
    }

    public function review(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        // Staff agents may submit and maintain their own profile, but only an
        // organisation admin can change its review state.
        abort_unless($request->user()?->hasRole('admin'), 403);
        $this->assertSameOrganization($request, $agentProfile);
        $data = $request->validate(['status' => [Rule::in(['approved', 'published', 'rejected', 'suspended', 'unpublished'])], 'reason' => ['nullable', 'string', 'max:2000']]);
        $from = $agentProfile->status;
        $to = $data['status'] === 'unpublished' ? 'approved' : $data['status'];
        $agentProfile->update(['status' => $to, 'is_visible' => $to === 'published', 'published_at' => $to === 'published' ? ($agentProfile->published_at ?? now()) : $agentProfile->published_at]);
        $this->event($agentProfile, $request, 'reviewed', $from, $to, $data['reason'] ?? null);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])), 'Agent profile status updated.');
    }

    public function archive(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        $from = $agentProfile->status;
        $agentProfile->update(['status' => 'archived', 'is_visible' => false]);
        $this->event($agentProfile, $request, 'archived', $from, 'archived');
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])), 'Agent profile archived successfully.');
    }

    public function restore(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        $from = $agentProfile->status;
        $agentProfile->update(['status' => 'approved', 'is_visible' => false]);
        $this->event($agentProfile, $request, 'restored', $from, 'approved');
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'agentType', 'organization'])), 'Agent profile restored successfully.');
    }

    public function events(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $this->assertSameOrganization($request, $agentProfile);
        return $this->success($agentProfile->events()->with('user')->get()->map(fn (AgentProfileEvent $event): array => [
            'id' => $event->id, 'event_type' => $event->event_type, 'from_status' => $event->from_status,
            'to_status' => $event->to_status, 'reason' => $event->reason, 'user' => $event->user?->name,
            'created_at' => $event->created_at?->toISOString(),
        ])->values());
    }

    public function uploadMedia(Request $request, AgentProfile $agentProfile, PublicMediaEntitlementService $mediaEntitlements): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        $request->validate([
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'cover_image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'gallery' => ['nullable', 'array', 'max:20'],
            'gallery.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'videos' => ['nullable', 'array', 'max:5'],
            'videos.*' => ['file', 'mimetypes:video/mp4,video/quicktime,video/webm', 'max:51200'],
        ]);
        $agentProfile->load('organization');
        $imageFiles = count((array) $request->file('gallery', [])) + ($request->hasFile('photo') ? 1 : 0) + ($request->hasFile('cover_image') ? 1 : 0);
        $videoFiles = count((array) $request->file('videos', []));
        $mediaEntitlements->assertUploadAllowed($agentProfile->organization, 'agent', 'image', (int) $agentProfile->media()->whereIn('media_type', ['agent_photo', 'agent_cover', 'agent_gallery'])->count(), $imageFiles);
        $mediaEntitlements->assertUploadAllowed($agentProfile->organization, 'agent', 'video', (int) $agentProfile->media()->where('media_type', 'agent_video')->count(), $videoFiles);
        $this->storeAgentMedia($agentProfile, $request, 'photo', 'agent_photo', true);
        $this->storeAgentMedia($agentProfile, $request, 'cover_image', 'agent_cover', true);
        $this->storeAgentMedia($agentProfile, $request, 'gallery', 'agent_gallery');
        $this->storeAgentMedia($agentProfile, $request, 'videos', 'agent_video');
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['media', 'user', 'agentType', 'organization'])), 'Agent media uploaded successfully.');
    }

    public function deleteMedia(Request $request, AgentProfile $agentProfile, Media $media): JsonResponse
    {
        $this->assertCanManageProfile($request, $agentProfile);
        abort_unless($media->agent_profile_id === $agentProfile->id, 404);
        $path = ltrim((string) parse_url($media->file_url, PHP_URL_PATH), '/');
        $path = preg_replace('#^storage/#', '', $path) ?? $path;
        if ($path && Storage::disk('public')->exists($path)) Storage::disk('public')->delete($path);
        $media->delete();
        return $this->success([], 'Agent media deleted successfully.');
    }

    public function own(Request $request): JsonResponse
    {
        $profile = AgentProfile::query()->where('organization_id', $request->user()->organization_id)->where('user_id', $request->user()->id)->first();
        // A profile is optional for eligible organisation users. Return an
        // empty successful response so the portal can render its normal
        // "create profile" state without producing a noisy 404.
        return $this->success($profile ? new AgentProfileResource($profile->load(['user', 'agentType', 'organization'])) : null);
    }

    public function updateOwn(AgentProfileRequest $request): JsonResponse
    {
        $profile = AgentProfile::query()->where('organization_id', $request->user()->organization_id)->where('user_id', $request->user()->id)->firstOrFail();
        $data = $request->validated();
        unset($data['user_id'], $data['status'], $data['is_visible']);
        $profile->update($data);
        return $this->success(new AgentProfileResource($profile->fresh()->load(['user', 'agentType', 'organization'])), 'Professional profile updated successfully.');
    }

    private function agentType(): OrganizationType
    {
        return OrganizationType::query()->where('module', 'Agents')->where('capability_profile', 'real-estate-agent')->where('is_active', true)->firstOrFail();
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'agent';
        $slug = $base;
        $index = 2;
        while (AgentProfile::query()->where('slug', $slug)->exists()) $slug = $base.'-'.$index++;
        return $slug;
    }

    private function assertSameOrganization(Request $request, AgentProfile $profile): void
    {
        abort_unless($profile->organization_id === $request->user()->organization_id, 403);
    }

    private function assertCanManageProfile(Request $request, AgentProfile $profile): void
    {
        $this->assertSameOrganization($request, $profile);
        abort_unless($request->user()?->hasRole('admin') || $profile->user_id === $request->user()?->id, 403);
    }

    private function event(AgentProfile $profile, Request $request, string $type, ?string $from, ?string $to, ?string $reason = null): void
    {
        AgentProfileEvent::create(['agent_profile_id' => $profile->id, 'user_id' => $request->user()->id, 'event_type' => $type, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason]);
    }

    private function storeAgentMedia(AgentProfile $profile, Request $request, string $key, string $type, bool $replace = false): void
    {
        $files = $request->file($key, []);
        if (!is_array($files)) $files = [$files];
        if ($replace && $files !== []) {
            $profile->media()->where('media_type', $type)->get()->each(function (Media $media): void { $media->delete(); });
        }
        $sort = (int) ($profile->media()->where('media_type', $type)->max('sort_order') ?? 0);
        foreach ($files as $file) {
            if (!$file) continue;
            $path = $file->storePublicly("agent-profiles/{$profile->id}/{$type}", 'public');
            $profile->media()->create(['file_url' => $path, 'media_type' => $type, 'is_primary' => $replace || $sort === 0, 'sort_order' => ++$sort]);
        }
    }
}
