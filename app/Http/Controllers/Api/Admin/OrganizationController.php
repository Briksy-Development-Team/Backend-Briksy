<?php  
 
namespace App\Http\Controllers\Api\Admin; 

use App\Http\Controllers\Api\Controller; 
use App\Http\Requests\Api\SuperAdmin\OrganizationUpdateRequest;
use App\Http\Resources\Admin\AdminOrganizationResource; 
use App\Models\Organization; 
use App\Models\MarketingReel;
use App\Support\Query\ApiQueryBuilder;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Http\Exceptions\HttpResponseException; 
use Illuminate\Http\JsonResponse; 
use Illuminate\Http\Request; 
use Illuminate\Support\Facades\Storage;
use App\Services\Webhooks\WebhookDispatcherService;
use Illuminate\Support\Arr;

class OrganizationController extends Controller 
{ 
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly PlanCapabilityResolver $planCapabilities,
    )
    {
    }

    public function index(Request $request): JsonResponse 
    { 
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            return response()->json([
                'success' => false,
                'message' => 'Admin account is not assigned to an organization.',
            ], 403);
        }

        $query = Organization::query()
            ->whereKey($organizationId)
            ->with(['organizationType', 'serviceCategory', 'marketingReels', 'offices'])
            ->withCount(['users as staff_count' => fn ($userQuery) => $userQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', 'admin_staff'))]);
 
        ApiQueryBuilder::applySearch( 
            $query, 
            $request->string('search')->toString(), 
            ['name', 'contact_email', 'abn', 'acn'] 
        );
 
        if ($status = $request->input('filters.status')) { 
            if ($status === 'Active') { 
                $query->whereNull('deleted_at'); 
            } 
 
            if ($status === 'Blocked') { 
                $query->whereNotNull('deleted_at'); 
            } 
        } 
 
        if ($type = $request->input('filters.type')) { 
            $query->whereHas('organizationType', static function ($typeQuery) use ($type): void { 
                $typeQuery->where('name', $type); 
            }); 
        } 
 
        ApiQueryBuilder::applySort( 
            $query, 
            $request->input('sortBy'), 
            $request->input('sortOrder', 'desc'), 
            [ 
                'id' => 'id', 
                'name' => 'name', 
                'email' => 'contact_email', 
                'status' => 'deleted_at', 
                'created_at' => 'created_at', 
                'updated_at' => 'updated_at', 
            ], 
            'created_at' 
        );
 
        $organizations = $query->paginate( 
            ApiQueryBuilder::normalizePerPage($request->integer('pageSize'), 10, 100) 
        ); 
 
        return $this->paginated( 
            AdminOrganizationResource::collection($organizations)->resolve(), 
            $organizations, 
            'Organizations retrieved successfully.' 
        ); 
    } 

    public function current(Request $request): JsonResponse
    {
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            return response()->json([
                'success' => false,
                'message' => 'Admin account is not assigned to an organization.',
            ], 403);
        }

        $organization = Organization::query()
            ->with(['organizationType', 'serviceCategory', 'marketingReels', 'offices'])
            ->withCount(['users as staff_count' => fn ($userQuery) => $userQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', 'admin_staff'))])
            ->findOrFail($organizationId);

        return $this->success(
            new AdminOrganizationResource($organization),
            'Organization retrieved successfully.'
        );
    }
 
    public function show(Organization $organization): JsonResponse 
    { 
        $organizationId = request()->user()?->organization_id;

        abort_unless($organizationId && $organization->id === $organizationId, 403);

        $organization->loadMissing(['organizationType', 'serviceCategory', 'marketingReels', 'offices']);
        $organization->loadCount(['users as staff_count' => fn ($userQuery) => $userQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', 'admin_staff'))]);
 
        return $this->success( 
            new AdminOrganizationResource($organization), 
            'Organization retrieved successfully.' 
        ); 
    } 

    public function update(OrganizationUpdateRequest $request, Organization $organization): JsonResponse
    {
        $organizationId = $request->user()?->organization_id;

        abort_unless($organizationId && $organization->id === $organizationId, 403);

        $validated = $request->validated();

        $organization->loadMissing(['organizationType', 'serviceCategory', 'marketingReels']);
        if ($organization->organizationType?->isAgentType()) {
            $entitlements = $this->planCapabilities->resolved($request->user());
            $areas = $validated['service_areas'] ?? null;
            $reels = $validated['reel_urls'] ?? null;
            $areaLimit = $entitlements['limits']['service_areas'] ?? null;
            $reelLimit = $entitlements['limits']['reels'] ?? 0;

            if (is_array($areas) && $areaLimit !== null && count($areas) > (int) $areaLimit) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'message' => sprintf('Your plan allows up to %d service areas.', $areaLimit),
                ], 422));
            }

            $uploadedReels = MarketingReel::query()->where('organization_id', $organization->id)->where('model_type', Organization::class)->where('model_id', $organization->id)->count();
            if (is_array($reels) && $reelLimit !== null && $uploadedReels + count($reels) > (int) $reelLimit) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'message' => sprintf('Your plan allows up to %d reels.', $reelLimit),
                ], 422));
            }

            if (!empty($validated['intro_video_url']) && (int) ($entitlements['limits']['videos'] ?? 0) < 1) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'message' => 'Intro video media is not included in your current plan.',
                ], 422));
            }
        }

        if (array_key_exists('abn', $validated)) {
            $validated['abn'] = preg_replace('/\s+/', '', (string) $validated['abn']);
        }

        $offices = array_key_exists('offices', $validated) ? $validated['offices'] : null;
        unset($validated['offices']);
        $organization->fill($validated);
        $organization->save();
        if ($offices !== null) {
            $keptIds = [];
            foreach ($offices as $office) {
                $officeModel = !empty($office['id'])
                    ? $organization->offices()->whereKey($office['id'])->first()
                    : null;
                $officeModel ??= $organization->offices()->make();
                $officeModel->fill(Arr::except($office, ['id']));
                $organization->offices()->save($officeModel);
                $keptIds[] = $officeModel->id;
            }
            $officeQuery = $organization->offices();
            if ($keptIds) {
                $officeQuery->whereNotIn('id', $keptIds);
            }
            $officeQuery->delete();
        }
        $organization->loadMissing(['organizationType', 'serviceCategory', 'marketingReels', 'offices']);

        $this->webhookDispatcher->dispatch(
            'company.updated',
            [
                'company_id' => $organization->id,
                'name' => $organization->name,
                'contact_email' => $organization->contact_email,
                'contact_phone' => $organization->contact_phone,
            ],
            $organization,
            $request->user(),
            sprintf('company.updated:%s', $organization->id)
        );

        return $this->success(
            new AdminOrganizationResource($organization),
            'Organization updated successfully.'
        );
    }

    public function uploadMedia(Request $request, Organization $organization): JsonResponse
    {
        $organizationId = $request->user()?->organization_id;
        abort_unless($organizationId && $organization->id === $organizationId, 403);

        $entitlements = $this->planCapabilities->resolved($request->user());
        if (!$entitlements['active'] || !($entitlements['features']['business_profile']['enabled'] ?? false)) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'code' => 'PLAN_BUSINESS_PROFILE_NOT_INCLUDED',
                'message' => 'Business Profile media is not included in your current plan.',
            ], 422));
        }

        $request->validate([
            'profile_image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'banner_image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        if ($request->hasFile('profile_image')) {
            $organization->logo_url = $this->replaceStoredImage($organization->logo_url, $request->file('profile_image'), "organizations/{$organization->id}/profile");
        }

        if ($request->hasFile('banner_image')) {
            $organization->banner_url = $this->replaceStoredImage($organization->banner_url, $request->file('banner_image'), "organizations/{$organization->id}/banner");
        }

        $organization->save();
        $organization->loadMissing(['organizationType', 'marketingReels']);

        return $this->success(new AdminOrganizationResource($organization), 'Organization images updated successfully.');
    }

    private function replaceStoredImage(?string $oldPath, mixed $file, string $directory): string
    {
        $oldStoragePath = preg_replace('#^storage/#', '', ltrim((string) $oldPath, '/')) ?? '';
        if ($oldStoragePath !== '' && Storage::disk('public')->exists($oldStoragePath)) {
            Storage::disk('public')->delete($oldStoragePath);
        }

        return 'storage/'.ltrim($file->storePublicly($directory, 'public'), '/');
    }
}
