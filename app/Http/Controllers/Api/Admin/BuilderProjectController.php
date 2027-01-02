<?php

namespace App\Http\Controllers\Api\Admin;

use App\Rules\AustralianPostcode;
use App\Http\Controllers\Api\Controller;
use App\Http\Resources\Admin\AdminBuilderProjectResource;
use App\Models\BuilderProject;
use App\Models\Media;
use App\Services\PublicMediaEntitlementService;
use App\Services\NotificationService;
use App\Support\Business\PlanCapabilityResolver;
use App\Support\Properties\PropertyWorkflow;
use App\Rules\AustralianState;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

class BuilderProjectController extends Controller
{
    public function __construct(
        private readonly PlanCapabilityResolver $planCapabilities,
        private readonly PublicMediaEntitlementService $mediaEntitlements,
        private readonly NotificationService $notificationService,
    ) {}
    public function index(Request $request)
    {
        $query = BuilderProject::where('organization_id', $request->user()->organization_id);
        if ($request->filled('filter.status')) {
            $query->where('status', $request->string('filter.status')->toString());
        } else {
            $query->where('status', '!=', PropertyWorkflow::STATUS_ARCHIVED);
        }
        $items = $query->latest()->paginate($request->integer('items_per_page', 20));
        return $this->paginated($items, $items, 'Builder projects retrieved successfully.');
    }

    public function show(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->organization_id === $request->user()->organization_id, 404);
        $builderProject->load(['organization', 'creator', 'reviewer', 'media', 'marketingReels']);

        return $this->success(new AdminBuilderProjectResource($builderProject), 'Builder project retrieved successfully.');
    }

    public function store(Request $request)
    {
        $entitlements = $this->planCapabilities->resolved($request->user());
        $feature = $this->planCapabilities->featureByKey($request->user(), 'projects');
        $limit = $entitlements['limits']['projects'] ?? 0;
        $used = BuilderProject::where('organization_id', $request->user()->organization_id)->count();
        if (!$entitlements['active']) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'message' => 'An active subscription is required.'], 402));
        }
        if (!($feature['enabled'] ?? false)) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_FEATURE_REQUIRED', 'message' => 'Your current plan does not include Builder Projects.'], 403));
        }
        if ($limit !== null && $used >= (int) $limit) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_PROJECT_LIMIT_REACHED', 'message' => sprintf('Your plan allows up to %d projects.', $limit)], 422));
        }
        $data = $this->validatedProjectData($request, true);
        $this->assertMediaEntitlements($request);
        $data['organization_id'] = $request->user()->organization_id;
        $data['created_by'] = $request->user()->id;
        $data['status'] = PropertyWorkflow::STATUS_PENDING_REVIEW;
        $data['submitted_at'] = now();
        $data['reviewed_by'] = null;
        $data['reviewed_at'] = null;
        $data['rejection_reason'] = null;
        $data['published_at'] = null;
        $project = BuilderProject::create($data);
        $this->storeProjectMedia($project, $request);
        $this->notifyProjectSubmitted($request, $project->fresh(['organization']));

        return $this->created(new AdminBuilderProjectResource($project->load('media')), 'Builder project created successfully.');
    }

    public function update(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->organization_id === $request->user()->organization_id, 404);

        $data = $this->validatedProjectData($request);
        $this->assertMediaEntitlements($request, $builderProject);

        $addressChanged = $this->hasAddressChanged($builderProject, $data);
        $requiresReview = $addressChanged || $builderProject->status === PropertyWorkflow::STATUS_PENDING_REVIEW;
        if ($requiresReview) {
            $data['status'] = PropertyWorkflow::STATUS_PENDING_REVIEW;
            $data['submitted_at'] = now();
            $data['reviewed_by'] = null;
            $data['reviewed_at'] = null;
            $data['rejection_reason'] = null;
            $data['published_at'] = $builderProject->status === PropertyWorkflow::STATUS_PUBLISHED
                ? ($builderProject->published_at ?? now())
                : null;
        } else {
            unset($data['status']);
        }
        $builderProject->update($data);
        $this->storeProjectMedia($builderProject, $request);
        if ($requiresReview) {
            $this->notifyProjectSubmitted($request, $builderProject->fresh(['organization']), true);
        }

        return $this->success(new AdminBuilderProjectResource($builderProject->fresh()->load('media')), 'Builder project updated successfully.');
    }

    public function destroy(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->organization_id === $request->user()->organization_id, 404);
        $builderProject->delete();

        return $this->success([], 'Builder project deleted successfully.');
    }

    public function archive(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->organization_id === $request->user()->organization_id, 404);
        $builderProject->update([
            'archived_from_status' => $builderProject->status === PropertyWorkflow::STATUS_ARCHIVED
                ? $builderProject->archived_from_status
                : $builderProject->status,
            'status' => PropertyWorkflow::STATUS_ARCHIVED,
        ]);
        return $this->success([], 'Builder project archived successfully.');
    }

    public function restore(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->organization_id === $request->user()->organization_id, 404);
        $builderProject->update([
            'status' => $builderProject->archived_from_status ?: PropertyWorkflow::STATUS_PUBLISHED,
            'archived_from_status' => null,
        ]);
        return $this->success([], 'Builder project restored successfully.');
    }

    private function validatedProjectData(Request $request, bool $includeStatus = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'project_type' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:20000'],
            'features' => ['nullable', 'array', 'max:30'],
            'features.*' => ['required', 'string', 'max:80'],
            'location' => ['nullable', 'string', 'max:150'],
            'state' => ['nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'images' => ['nullable', 'array', 'max:50'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:102400'],
            'videos' => ['nullable', 'array', 'max:20'],
            // Browser uploads are not consistent about the reported MIME type
            // (some valid files arrive as application/octet-stream). The
            // extension rule is the reliable check here; storage still only
            // accepts the explicitly supported video formats.
            'videos.*' => ['file', 'mimes:mp4,mov,avi,mkv,webm,m4v,ogv,3gp', 'max:1048576'],
        ];
        if ($includeStatus) {
            $rules['status'] = ['nullable', 'string', 'max:30'];
        }

        $data = $request->validate($rules);
        if (array_key_exists('state', $data)) {
            $data['state'] = AustralianState::normalize($data['state']);
        }
        return $data;
    }

    private function assertMediaEntitlements(Request $request, ?BuilderProject $project = null): void
    {
        $user = $request->user();
        if (!$user || $user->isSuperAdmin() || $user->isGlobalStaff()) {
            return;
        }

        $images = count((array) $request->file('images', []));
        $videos = count((array) $request->file('videos', []));
        $existingImages = $project?->media()->where('media_type', 'image')->count() ?? 0;
        $existingVideos = $project?->media()->where('media_type', 'video')->count() ?? 0;
        $this->mediaEntitlements->assertUploadAllowed($user->organization, 'project', 'image', $existingImages, $images);
        $this->mediaEntitlements->assertUploadAllowed($user->organization, 'project', 'video', $existingVideos, $videos);
        $this->mediaEntitlements->assertVideoLength($user->organization, (array) $request->file('videos', []));
    }

    private function storeProjectMedia(BuilderProject $project, Request $request): void
    {
        $mediaOrder = (int) ($project->media()->max('sort_order') ?? 0);
        foreach ((array) $request->file('images', []) as $index => $file) {
            $path = $file->storePublicly("builder-projects/{$project->id}/images", 'public');
            Media::query()->create([
                'property_listing_id' => null,
                'builder_project_id' => $project->id,
                'file_url' => 'storage/' . ltrim($path, '/'),
                'media_type' => 'image',
                'is_primary' => $index === 0 && $mediaOrder === 0,
                'sort_order' => ++$mediaOrder,
            ]);
        }
        foreach ((array) $request->file('videos', []) as $file) {
            $path = $file->storePublicly("builder-projects/{$project->id}/videos", 'public');
            Media::query()->create([
                'property_listing_id' => null,
                'builder_project_id' => $project->id,
                'file_url' => 'storage/' . ltrim($path, '/'),
                'media_type' => 'video',
                'is_primary' => false,
                'sort_order' => ++$mediaOrder,
            ]);
        }
    }

    private function notifyProjectSubmitted(Request $request, BuilderProject $project, bool $resubmitted = false): void
    {
        $this->notificationService->notifySuperAdminTeam(
            $this->notificationService->buildPayload(
                PropertyWorkflow::ACTION_PROJECT_SUBMITTED,
                $resubmitted ? 'Builder project resubmitted for review' : 'New builder project submitted for review',
                sprintf(
                    'Project "%s" from %s was submitted by %s.',
                    $project->name,
                    $project->organization?->name ?? 'an organisation',
                    $request->user()?->name ?? 'a user'
                ),
                BuilderProject::class,
                $project->id,
                "/super-admin/builder-projects/{$project->id}",
                'high',
                $request->user()?->id,
                $project->organization_id
            ),
            $resubmitted ? 'Builder project resubmitted for review' : 'New builder project submitted',
            'Review project'
        );
    }

    private function hasAddressChanged(BuilderProject $project, array $data): bool
    {
        foreach (['location', 'state', 'postcode', 'latitude', 'longitude'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            if ((string) ($data[$field] ?? '') !== (string) ($project->getAttribute($field) ?? '')) {
                return true;
            }
        }

        return false;
    }
}
