<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\PropertyListingIndexRequest;
use App\Http\Requests\Api\Admin\PropertyListingStoreRequest;
use App\Http\Requests\Api\Admin\PropertyListingUpdateRequest;
use App\Http\Resources\Admin\AdminPropertyListingResource;
use App\Models\ActivityLog;
use App\Models\Media;
use App\Models\AgentProfile;
use App\Models\PropertyListing;
use App\Models\PropertyAnalyticsEvent;
use App\Services\DynamicIdGeneratorService;
use App\Services\NotificationService;
use App\Services\PublicMediaEntitlementService;
use App\Services\PropertyFeatureSyncService;
use App\Support\Properties\PropertyWorkflow;
use App\Support\Properties\PropertyAddressFormatter;
use App\Support\Business\BusinessModuleResolver;
use App\Support\Business\PlanCapabilityResolver;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class PropertyController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly DynamicIdGeneratorService $idGenerator,
        private readonly BusinessModuleResolver $moduleResolver,
        private readonly PlanCapabilityResolver $planCapabilities,
        private readonly PublicMediaEntitlementService $mediaEntitlements,
        private readonly PropertyFeatureSyncService $featureSync,
    )
    {
    }

    public function index(PropertyListingIndexRequest $request): JsonResponse
    {
        $this->assertPropertyCategory($request);
        $query = $this->baseQuery($request);
        ApiQueryBuilder::applySearch($query, $request->search(), $request->searchableColumns());
        $this->applyFilters($query, $request);
        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at');

        $properties = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            AdminPropertyListingResource::collection($properties),
            $properties,
            'Property listings retrieved successfully.'
        );
    }

    public function map(PropertyListingIndexRequest $request): JsonResponse
    {
        $this->assertPropertyCategory($request);
        $query = $this->baseQuery($request);
        ApiQueryBuilder::applySearch($query, $request->search(), $request->searchableColumns());
        $this->applyFilters($query, $request);

        $properties = $query
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        return $this->success(
            AdminPropertyListingResource::collection($properties)->resolve(),
            'Property map data retrieved successfully.'
        );
    }

    public function show(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        $this->assertPropertyCategory($request);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);

        $propertyListing->load([
            'organization.organizationType',
            'agentProfiles.user',
            'agentProfiles.organization',
            'creator',
            'media',
            'marketingReels',
            'propertyType',
            'features.group',
            'reviewer',
            'locationVerifier',
            'offers.creator',
            'activityLogs.user',
        ])->loadCount('inquiries');
        $propertyListing->setAttribute('views_count', PropertyAnalyticsEvent::query()
            ->where('property_listing_id', $propertyListing->id)
            ->where('event_type', 'property_view')
            ->whereBetween('occurred_at', [now()->subDays(29)->startOfDay(), now()->endOfDay()])
            ->count());

        return $this->success(
            new AdminPropertyListingResource($propertyListing),
            'Property listing retrieved successfully.'
        );
    }

    public function agents(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);

        return $this->success(
            $propertyListing->agentProfiles()->with(['user', 'organization'])->get(),
            'Property agents retrieved successfully.'
        );
    }

    public function assignAgents(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);

        $data = $request->validate([
            'agent_profile_ids' => ['array'],
            'agent_profile_ids.*' => ['uuid', 'distinct'],
        ]);
        $ids = $data['agent_profile_ids'] ?? [];
        $validIds = AgentProfile::query()
            ->where('organization_id', $propertyListing->org_id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        abort_unless(count($validIds) === count($ids), 422, 'Every selected agent must belong to this organisation.');
        $propertyListing->agentProfiles()->sync($validIds);

        return $this->success(
            $propertyListing->agentProfiles()->with(['user', 'organization'])->get(),
            'Property agent assignments updated.'
        );
    }

    public function store(PropertyListingStoreRequest $request): JsonResponse
    {
        $this->assertPropertyCategory($request);
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            return response()->json([
                'success' => false,
                'message' => 'Admin account is not assigned to an organization.',
            ], 403);
        }

        $this->assertMediaEntitlements($request);

        $limit = $this->planCapabilities->resolved($request->user())['limits']['property_listings'] ?? 0;
        $used = PropertyListing::query()->where('org_id', $organizationId)->count();
        if ($limit !== null && $used >= (int) $limit) {
            return response()->json([
                'success' => false,
                'code' => 'PLAN_PROPERTY_LIMIT_REACHED',
                'message' => sprintf('Your plan allows up to %d property listings.', $limit),
            ], 422);
        }

        $listing = PropertyListing::query()->create([
            'org_id' => $organizationId,
            'creator_id' => $request->user()->id,
            'generated_id' => $this->idGenerator->generate('properties'),
            'property_type_id' => $request->input('property_type_id'),
            'transaction_status' => $request->input('transaction_status'),
            'is_auction' => $request->boolean('is_auction'),
            'auction_date' => $request->input('auction_date'),
            'auction_time' => $request->input('auction_time'),
            'auction_venue' => $request->input('auction_venue'),
            'auctioneer' => $request->input('auctioneer'),
            'auction_contact' => $request->input('auction_contact'),
            'auction_description' => $request->input('auction_description'),
            'listing_purpose' => $request->input('listing_purpose') ?: 'SELL',
            'price' => $request->input('price'),
            'pricing_type' => $request->input('pricing_type') ?: 'fixed',
            'price_min' => $request->input('pricing_type') === 'estimated' ? $request->input('price_min') : null,
            'price_max' => $request->input('pricing_type') === 'estimated' ? $request->input('price_max') : null,
            'land_area_sqm' => $request->input('land_area_sqm'),
            'land_area_unit' => $request->input('land_area_unit') ?: 'sqm',
            'floor_area_sqm' => $request->input('floor_area_sqm'),
            'floor_area_unit' => $request->input('floor_area_unit') ?: 'sqm',
            'carpet_area' => $request->input('carpet_area'),
            'carpet_area_unit' => $request->input('carpet_area_unit') ?: 'sqm',
            'bedroom_option' => $this->normalizeCountOption($request->input('bedroom_option'), 5),
            'bathroom_option' => $this->normalizeCountOption($request->input('bathroom_option'), 3),
            'car_space_option' => $this->normalizeCountOption($request->input('car_space_option'), 3),
            'avg_prop_rating' => 0,
            'address_line_1' => $request->input('address_line_1') ?? $request->input('address'),
            'address_line_2' => $request->input('address_line_2'),
            'latitude' => $request->input('latitude'),
            'longitude' => $request->input('longitude'),
            'title' => PropertyAddressFormatter::format($request->all(), $request->input('title')),
            'description' => $request->input('description'),
            'address' => $request->input('address'),
            'full_address' => $request->input('full_address') ?? $request->input('address'),
            'status' => $request->input('status'),
            'suburb' => $request->input('suburb'),
            'state' => $request->input('state'),
            'postcode' => $request->input('postcode'),
            'country' => $request->input('country') ?? 'Australia',
            'formatted_address' => $request->input('formatted_address') ?? $request->input('full_address'),
            'place_id' => $request->input('place_id'),
            'status' => PropertyWorkflow::STATUS_PENDING_REVIEW,
            'submitted_at' => now(),
            'location_verified' => false,
            'location_verified_by' => null,
            'location_verified_at' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
            'published_at' => null,
        ]);

        $this->featureSync->sync($listing, $request->input('features', []), $request->input('feature_values', []));
        $this->featureSync->syncLegacyCounts($listing, array_keys(array_intersect_key(
            $request->all(),
            array_flip(['bedroom_option', 'bathroom_option', 'car_space_option'])
        )));
        $this->storeListingMedia($listing, $request);
        $this->recordPropertyActivity(
            $request,
            $listing,
            PropertyWorkflow::ACTION_CREATED,
            sprintf('Property "%s" created.', $listing->title),
            null,
            $listing->toArray(),
            ['title' => 'Property created']
        );
        $this->recordPropertyActivity(
            $request,
            $listing,
            PropertyWorkflow::ACTION_SUBMITTED,
            sprintf('Property "%s" submitted for review.', $listing->title),
            null,
            ['status' => PropertyWorkflow::STATUS_PENDING_REVIEW],
            ['title' => 'Submitted for review']
        );

        $listing->load(['organization.organizationType', 'creator', 'media', 'marketingReels', 'propertyType', 'features.group', 'reviewer', 'locationVerifier', 'activityLogs.user']);

        $this->notificationService->notifySuperAdminTeam(
                $this->notificationService->buildPayload(
                    PropertyWorkflow::ACTION_SUBMITTED,
                    'New property submitted for review',
                sprintf(
                    'Property "%s" from %s was submitted by %s on %s.',
                    $listing->title,
                    $listing->organization?->name ?? 'an organisation',
                    $request->user()?->name ?? 'a user',
                    now()->toDateString()
                ),
                PropertyListing::class,
                $listing->id,
                    "/super-admin/property-management/{$listing->generated_id}",
                    'high',
                    $request->user()?->id,
                    $organizationId
                ),
            'New property added',
                'Review property'
        );

        return $this->created(
            new AdminPropertyListingResource($listing),
            'Property listing created successfully.'
        );
    }

    public function update(PropertyListingUpdateRequest $request, PropertyListing $propertyListing): JsonResponse
    {
        $this->assertPropertyCategory($request);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);

        $before = $propertyListing->replicate()->toArray();
        $validated = $request->validated();
        $features = array_key_exists('features', $validated) ? $validated['features'] : null;
        unset($validated['features']);
        $featureValues = array_key_exists('feature_values', $validated) ? $validated['feature_values'] : [];
        unset($validated['feature_values']);
        $legacyCountFields = array_keys(array_intersect_key(
            $validated,
            array_flip(['bedroom_option', 'bathroom_option', 'car_space_option'])
        ));
        foreach (['bedroom_option' => 5, 'bathroom_option' => 3, 'car_space_option' => 3] as $field => $plusThreshold) {
            if (array_key_exists($field, $validated)) $validated[$field] = $this->normalizeCountOption($validated[$field], $plusThreshold);
        }
        if (array_key_exists('address', $validated) && !array_key_exists('full_address', $validated)) {
            $validated['full_address'] = $validated['address'];
        }
        if (array_key_exists('address_line_1', $validated) && !array_key_exists('address', $validated)) {
            $validated['address'] = $validated['address_line_1'];
        }
        if (array_key_exists('formatted_address', $validated) && !array_key_exists('full_address', $validated)) {
            $validated['full_address'] = $validated['formatted_address'];
        }
        $validated['title'] = PropertyAddressFormatter::format(
            array_merge($propertyListing->toArray(), $validated),
            $propertyListing->title,
        );
        if (array_key_exists('country', $validated) && blank($validated['country'])) {
            $validated['country'] = 'Australia';
        }
        if (array_key_exists('is_auction', $validated) && ! $validated['is_auction']) {
            $validated = array_merge($validated, [
                'auction_date' => null,
                'auction_time' => null,
                'auction_venue' => null,
                'auctioneer' => null,
                'auction_contact' => null,
                'auction_description' => null,
            ]);
        }
        if (($validated['pricing_type'] ?? $propertyListing->pricing_type ?? 'fixed') === 'estimated') {
            $validated['price'] = null;
        } else {
            $validated['pricing_type'] = 'fixed';
            $validated['price_min'] = null;
            $validated['price_max'] = null;
        }

        // Location verification is managed by the dedicated verification
        // action. Preserve it during normal property edits (including media
        // and amenity changes) so an edit cannot make a verified listing look
        // unverified.
        $validated['location_verified'] = $propertyListing->location_verified;
        $validated['location_verified_by'] = $propertyListing->location_verified_by;
        $validated['location_verified_at'] = $propertyListing->location_verified_at;

        // Review is required only when a property is created. Normal edits,
        // including address, media, and amenity changes, preserve the current
        // publication status and never resubmit the listing to Superadmin.
        $requiresReview = false;
        unset($validated['status']);

        $typeId = $validated['property_type_id'] ?? $propertyListing->property_type_id;
        $typeCategory = \App\Models\PropertyType::query()->whereKey($typeId)->value('category');
        if ($typeCategory === 'commercial') {
            abort_if(blank($validated['transaction_status'] ?? $propertyListing->transaction_status), 422, 'A commercial transaction status is required.');
        }

        $this->assertMediaEntitlements($request, $propertyListing);
        $propertyListing->fill($validated);
        $propertyListing->save();
        if ($features !== null) {
            $this->featureSync->sync($propertyListing, $features, $featureValues);
        }
        $this->featureSync->syncLegacyCounts($propertyListing, $legacyCountFields);

        $this->storeListingMedia($propertyListing, $request);
        $this->recordPropertyActivity(
            $request,
            $propertyListing,
            PropertyWorkflow::ACTION_UPDATED,
            sprintf(
                'Property "%s" %s.',
                $propertyListing->title,
                $requiresReview ? 'updated and resubmitted for review' : 'updated'
            ),
            $before,
            $propertyListing->fresh()->toArray(),
            ['title' => 'Property updated']
        );
        $propertyListing->load(['organization.organizationType', 'creator', 'media', 'marketingReels', 'propertyType', 'features.group', 'reviewer', 'locationVerifier', 'activityLogs.user']);
        $propertyListing->loadMissing('offers.creator');

        return $this->success(
            new AdminPropertyListingResource($propertyListing),
            'Property listing updated successfully.'
        );
    }

    private function normalizeCountOption(mixed $value, int $plusThreshold): ?string
    {
        if ($value === null || $value === '' || (int) $value === 0) return null;
        return (int) $value >= $plusThreshold ? ($plusThreshold . '_plus') : (string) (int) $value;
    }

    private function hasAddressChanged(PropertyListing $propertyListing, array $validated): bool
    {
        foreach (['address', 'address_line_1', 'address_line_2', 'full_address', 'formatted_address', 'place_id', 'latitude', 'longitude', 'suburb', 'state', 'postcode', 'country'] as $field) {
            if (!array_key_exists($field, $validated)) {
                continue;
            }

            $incoming = $validated[$field];
            $existing = $propertyListing->getAttribute($field);
            if ((string) ($incoming ?? '') !== (string) ($existing ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function hasUploadedMedia(Request $request): bool
    {
        return $request->hasFile('images')
            || $request->hasFile('videos')
            || $request->hasFile('floorplan');
    }

    public function destroy(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        $this->assertPropertyCategory($request);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);

        $propertyListing->delete();

        return $this->success([], 'Property listing deleted successfully.');
    }

    public function archive(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        $this->assertPropertyCategory($request);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);
        $propertyListing->update([
            'archived_from_status' => $propertyListing->status === \App\Support\Properties\PropertyWorkflow::STATUS_ARCHIVED
                ? $propertyListing->archived_from_status
                : $propertyListing->status,
            'status' => \App\Support\Properties\PropertyWorkflow::STATUS_ARCHIVED,
        ]);
        return $this->success([], 'Property listing archived successfully.');
    }

    public function restore(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        $this->assertPropertyCategory($request);
        abort_unless($this->isInAdminOrganization($request, $propertyListing), 403);
        $propertyListing->update([
            'status' => $propertyListing->archived_from_status ?: \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED,
            'archived_from_status' => null,
        ]);
        return $this->success([], 'Property listing restored successfully.');
    }

    private function isInAdminOrganization(Request $request, PropertyListing $propertyListing): bool
    {
        $organizationId = $request->user()?->organization_id;

        return (bool) $organizationId && $propertyListing->org_id === $organizationId;
    }

    private function assertPropertyCategory(Request $request): void
    {
        abort_unless(
            $request->user()?->hasRole('super_admin')
                || in_array($this->moduleResolver->category($request->user()), ['real-estate', 'builders'], true),
            403,
            'Property submissions are only available to Real Estate and Builder organisations.'
        );
    }

    private function baseQuery(Request $request): Builder
    {
        $organizationId = $request->user()?->organization_id;

        if (!$organizationId) {
            abort(403, 'Admin account is not assigned to an organization.');
        }

        return PropertyListing::query()
            ->where('org_id', $organizationId)
            ->with(['organization.organizationType', 'creator', 'propertyType', 'media', 'marketingReels', 'features', 'offers.creator']);
    }

    private function applyFilters(Builder $query, PropertyListingIndexRequest $request): void
    {
        if ($request->filled('filter.status')) {
            $query->where('status', $request->string('filter.status')->toString());
        } else {
            // Archived listings are only visible when the admin explicitly
            // selects Status = Archived in the filters.
            $query->where('status', '!=', PropertyWorkflow::STATUS_ARCHIVED);
        }

        if ($request->filled('filter.suburb')) {
            $query->where('suburb', $request->string('filter.suburb')->toString());
        }

        if ($request->filled('filter.state')) {
            $query->where('state', $request->string('filter.state')->toString());
        }

        if ($request->filled('filter.postcode')) {
            $query->where('postcode', $request->string('filter.postcode')->toString());
        }

        if ($request->filled('filter.property_type_id')) {
            $query->where('property_type_id', $request->string('filter.property_type_id')->toString());
        }

        if ($request->filled('filter.listing_purpose')) {
            $query->where('listing_purpose', $request->string('filter.listing_purpose')->toString());
        }
        if ($request->filled('filter.transaction_status')) {
            $query->where('transaction_status', $request->string('filter.transaction_status')->toString());
        }

        if ($request->filled('filter.organization_id')) {
            $query->where('org_id', $request->string('filter.organization_id')->toString());
        }

        if ($request->filled('filter.organization_slug')) {
            $query->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('slug', $request->string('filter.organization_slug')->toString()));
        }

        if ($request->boolean('filter.verified_only')) {
            $query->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('is_verified', true));
        }
    }

    private function storeListingMedia(PropertyListing $listing, Request $request): void
    {
        $uploadedImages = $request->file('images', []);
        $uploadedVideos = $request->file('videos', []);
        $floorplan = $request->file('floorplan');

        $mediaOrder = (int) Media::query()
            ->where('property_listing_id', $listing->id)
            ->max('sort_order');

        foreach ($uploadedImages as $index => $file) {
            $path = $file->storePublicly("property-listings/{$listing->id}/images", 'public');

            Media::query()->create([
                'property_listing_id' => $listing->id,
                'file_url' => $this->storageUrl($request, $path),
                'media_type' => 'image',
                'is_primary' => $index === 0 && $mediaOrder === 0,
                'sort_order' => ++$mediaOrder,
            ]);
        }

        foreach ($uploadedVideos as $file) {
            $path = $file->storePublicly("property-listings/{$listing->id}/videos", 'public');

            Media::query()->create([
                'property_listing_id' => $listing->id,
                'file_url' => $this->storageUrl($request, $path),
                'media_type' => 'video',
                'is_primary' => false,
                'sort_order' => ++$mediaOrder,
            ]);
        }

        if ($floorplan) {
            $existing = $listing->media()->where('media_type', 'floorplan')->first();
            if ($existing) {
                $this->deleteMediaFile($existing);
                $existing->delete();
            }
            $path = $floorplan->storePublicly("property-listings/{$listing->id}/floorplans", 'public');
            Media::query()->create([
                'property_listing_id' => $listing->id,
                'file_url' => $this->storageUrl($request, $path),
                'media_type' => 'floorplan',
                'is_primary' => false,
                'sort_order' => 0,
            ]);
        }
    }

    private function assertMediaEntitlements(Request $request, ?PropertyListing $listing = null): void
    {
        $user = $request->user();
        if (!$user || $user->isSuperAdmin() || $user->isGlobalStaff()) {
            return;
        }

        $images = count((array) $request->file('images', []));
        $videos = count((array) $request->file('videos', []));
        $existingImages = $listing?->media()->where('media_type', 'image')->count() ?? 0;
        $existingVideos = $listing?->media()->where('media_type', 'video')->count() ?? 0;
        // A property with no active images is allowed to receive a replacement
        // upload, even if its plan image allowance is exhausted or zero.
        if ($existingImages > 0) {
            $this->mediaEntitlements->assertUploadAllowed($user->organization, 'property', 'image', $existingImages, $images);
        }
        $this->mediaEntitlements->assertUploadAllowed($user->organization, 'property', 'video', $existingVideos, $videos);
        $this->mediaEntitlements->assertVideoLength($user->organization, (array) $request->file('videos', []));
    }

    private function storageUrl(Request $request, string $path): string
    {
        // Keep persisted media deployment-neutral; resources expose absolute
        // URLs at response time and MediaController serves this relative path.
        return 'storage/'.ltrim($path, '/');
    }

    private function deleteMediaFile(Media $media): void
    {
        $path = preg_replace('#^storage/#', '', ltrim((string) $media->file_url, '/')) ?? (string) $media->file_url;
        if ($path !== '' && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    private function recordPropertyActivity(
        Request $request,
        PropertyListing $listing,
        string $action,
        string $description,
        ?array $oldValues = null,
        ?array $newValues = null,
        array $metadata = [],
    ): void {
        if (!Schema::hasTable('activity_logs')) {
            return;
        }

        $user = $request->user();

        ActivityLog::query()->create([
            'causer_id' => $user?->id,
            'subject_id' => $listing->id,
            'organization_id' => $listing->org_id,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'user_email' => $user?->email,
            'user_role' => $user?->roles?->pluck('name')->first(),
            'action' => $action,
            'module' => PropertyWorkflow::MODULE,
            'description' => $description,
            'method' => $request->method(),
            'route' => $request->path(),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'metadata' => $metadata,
        ]);
    }
}
