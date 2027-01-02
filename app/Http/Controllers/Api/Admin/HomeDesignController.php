<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Models\InclusionPackage;
use App\Models\HomeDesign;
use App\Models\HomeDesignApprovalEvent;
use App\Models\HomeDesignVariant;
use App\Models\Media;
use App\Models\Organization;
use App\Support\Properties\PropertyWorkflow;
use App\Services\PublicMediaEntitlementService;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HomeDesignController extends Controller
{
    public function __construct(private readonly PublicMediaEntitlementService $mediaEntitlements, private readonly PlanCapabilityResolver $planCapabilities) {}

    public function index(Request $request)
    {
        $query = HomeDesign::query()
            ->where('organization_id', $request->user()->organization_id)
            ->withCount(['variants', 'facades', 'interiorOptions'])
            ->latest();

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder
                ->where('name', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhere('category', 'like', "%{$search}%"));
        }
        if ($request->filled('filter.status')) {
            $query->where('status', $request->string('filter.status')->toString());
        } else {
            $query->where('status', '!=', PropertyWorkflow::STATUS_ARCHIVED);
        }

        $items = $query->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated($items, $items, 'Home designs retrieved successfully.');
    }

    public function show(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        return $this->success($homeDesign->load(['variants', 'facades', 'interiorOptions', 'inclusionPackages', 'approvalEvents.user', 'media']), 'Home design retrieved successfully.');
    }

    public function store(Request $request)
    {
        $design = DB::transaction(function () use ($request): HomeDesign {
            $this->assertCatalogueEntitlement($request);
            $data = $this->validated($request);
            $this->assertVariantEntitlement($request, count(array_filter((array) ($data['variants'] ?? []), fn ($variant): bool => filled($variant['name'] ?? null))));
            $data['organization_id'] = $request->user()->organization_id;
            $data['created_by'] = $request->user()->id;
            $data['slug'] = $this->uniqueSlug($data['slug'] ?? $data['name'], $data['organization_id']);
            $data['status'] = 'draft';
            $design = HomeDesign::create($data);
            $this->syncChildren($design, $request);
            return $design;
        });
        return $this->created($design->load(['variants', 'facades', 'interiorOptions']), 'Home design created successfully.');
    }

    public function update(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        $data = $this->validated($request, $homeDesign);
        if ($request->has('variants')) {
            $this->assertVariantEntitlement($request, count(array_filter((array) $data['variants'], fn ($variant): bool => filled($variant['name'] ?? null))), $homeDesign);
        }
        if (array_key_exists('slug', $data)) {
            $data['slug'] = $this->uniqueSlug($data['slug'] ?: $data['name'], $homeDesign->organization_id, $homeDesign->id);
        }
        unset($data['status']);
        $homeDesign->update($data);
        $this->syncChildren($homeDesign, $request);
        return $this->success($homeDesign->fresh()->load(['variants', 'facades', 'interiorOptions']), 'Home design updated successfully.');
    }

    public function duplicate(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        $copy = DB::transaction(function () use ($homeDesign, $request): HomeDesign {
            $this->assertCatalogueEntitlement($request);
            $copy = $homeDesign->replicate(['id', 'created_at', 'updated_at', 'published_at', 'submitted_at', 'reviewed_at', 'reviewed_by']);
            $copy->forceFill([
                'organization_id' => $request->user()->organization_id,
                'created_by' => $request->user()->id,
                'name' => 'Copy of ' . $homeDesign->name,
                'slug' => $this->uniqueSlug('copy-of-' . $homeDesign->slug, $request->user()->organization_id),
                'status' => 'draft',
                'verification_status' => 'unverified',
                'submitted_at' => null,
                'reviewed_at' => null,
                'reviewed_by' => null,
                'published_at' => null,
                'rejection_reason' => null,
            ])->save();

            $variantMap = [];
            foreach ($homeDesign->variants as $variant) {
                $newVariant = $copy->variants()->create($variant->only(['name', 'reference', 'status', 'specifications', 'pricing', 'minimum_lot_requirements', 'floorplans']));
                $variantMap[$variant->id] = $newVariant->id;
            }
            foreach ($homeDesign->facades as $facade) {
                $facadeData = $facade->only(['name', 'description', 'architectural_style', 'classification', 'additional_cost', 'images', 'variant_ids', 'status', 'is_primary']);
                $facadeData['variant_ids'] = collect($facadeData['variant_ids'] ?? [])->map(fn ($id) => $variantMap[$id] ?? null)->filter()->values()->all();
                $copy->facades()->create($facadeData);
            }
            foreach ($homeDesign->interiorOptions as $option) {
                $optionData = $option->only(['category', 'name', 'description', 'additional_cost', 'images', 'variant_ids', 'status', 'is_upgrade']);
                $optionData['variant_ids'] = collect($optionData['variant_ids'] ?? [])->map(fn ($id) => $variantMap[$id] ?? null)->filter()->values()->all();
                $copy->interiorOptions()->create($optionData);
            }
            $copy->inclusionPackages()->sync($homeDesign->inclusionPackages->pluck('id')->all());
            foreach ($homeDesign->media as $media) {
                $clone = $media->replicate(['id', 'created_at', 'updated_at', 'deleted_at']);
                $clone->forceFill(['home_design_id' => $copy->id, 'builder_profile_id' => null, 'builder_project_id' => null, 'builder_display_home_id' => null, 'builder_house_land_package_id' => null, 'property_listing_id' => null])->save();
            }
            return $copy;
        });

        return $this->created($copy->load(['variants', 'facades', 'interiorOptions', 'inclusionPackages', 'media']), 'Home design duplicated as a draft.');
    }

    public function submit(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        $fromStatus = $homeDesign->status;
        $homeDesign->forceFill(['status' => PropertyWorkflow::STATUS_PENDING_REVIEW, 'submitted_at' => now(), 'reviewed_at' => null, 'reviewed_by' => null, 'rejection_reason' => null])->save();
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'submitted', $fromStatus, $homeDesign->status);
        return $this->success($homeDesign, 'Home design submitted for review.');
    }

    public function archive(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        $fromStatus = $homeDesign->status;
        $homeDesign->update([
            'archived_from_status' => $fromStatus === 'archived' ? $homeDesign->archived_from_status : $fromStatus,
            'status' => 'archived',
            'published_at' => null,
        ]);
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'archived', $fromStatus, $homeDesign->status);
        return $this->success([], 'Home design archived successfully.');
    }

    public function restore(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        DB::transaction(function () use ($request, $homeDesign): void {
            $this->assertCatalogueEntitlement($request);
            $fromStatus = $homeDesign->status;
            $homeDesign->update([
                // Builder restores return to the private workflow. Public
                // visibility still requires the normal submit/approval path.
                'status' => $homeDesign->archived_from_status && $homeDesign->archived_from_status !== 'published'
                    ? $homeDesign->archived_from_status
                    : 'draft',
                'archived_from_status' => null,
            ]);
            $this->recordApprovalEvent($homeDesign, $request->user()->id, 'restored', $fromStatus, $homeDesign->status);
        });
        return $this->success([], 'Home design restored as a draft.');
    }

    public function uploadMedia(Request $request, HomeDesign $homeDesign)
    {
        $this->assertOwner($request, $homeDesign);
        $request->validate([
            'images' => ['nullable', 'array', 'max:50'],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:102400'],
            'videos' => ['nullable', 'array', 'max:20'],
            // Do not rely on the browser-reported MIME type; valid videos can
            // arrive as application/octet-stream depending on the browser and
            // source device. Laravel's mimes rule still verifies the content.
            'videos.*' => ['file', 'mimes:mp4,mov,avi,mkv,webm,m4v,ogv,3gp', 'max:1048576'],
            'floorplans' => ['nullable', 'array', 'max:30'],
            'floorplans.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:51200'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['file', 'mimes:pdf,doc,docx', 'max:51200'],
            'document_category' => ['nullable', 'in:general,information_pack,design_brochure,collection_brochure,standard_inclusions,upgrade_package,technical_specification'],
        ]);
        $images = (array) $request->file('images', []);
        $videos = (array) $request->file('videos', []);
        $floorplans = (array) $request->file('floorplans', []);
        $documents = (array) $request->file('documents', []);
        $documentCategory = $request->input('document_category', 'general');
        $organization = $request->user()->organization;
        $this->mediaEntitlements->assertUploadAllowed($organization, 'home_design', 'image', $homeDesign->media()->whereIn('media_type', ['image', 'floorplan'])->count(), count($images) + count($floorplans));
        $this->mediaEntitlements->assertUploadAllowed($organization, 'home_design', 'video', $homeDesign->media()->where('media_type', 'video')->count(), count($videos));
        $this->mediaEntitlements->assertVideoLength($organization, $videos);
        $this->mediaEntitlements->assertUploadAllowed($organization, 'home_design', 'document', $homeDesign->media()->where('media_type', 'document')->count(), count($documents));
        $sortOrder = (int) ($homeDesign->media()->max('sort_order') ?? 0);
        $hasPrimary = $homeDesign->media()->where('media_type', 'image')->where('is_primary', true)->exists();
        foreach ($images as $file) {
            $path = $file->storePublicly("home-designs/{$homeDesign->id}/images", 'public');
            Media::query()->create(['property_listing_id' => null, 'builder_project_id' => null, 'home_design_id' => $homeDesign->id, 'file_url' => 'storage/' . ltrim($path, '/'), 'media_type' => 'image', 'is_primary' => !$hasPrimary, 'sort_order' => ++$sortOrder]);
            $hasPrimary = true;
        }
        foreach ($videos as $file) {
            $path = $file->storePublicly("home-designs/{$homeDesign->id}/videos", 'public');
            Media::query()->create(['property_listing_id' => null, 'builder_project_id' => null, 'home_design_id' => $homeDesign->id, 'file_url' => 'storage/' . ltrim($path, '/'), 'media_type' => 'video', 'is_primary' => false, 'sort_order' => ++$sortOrder]);
        }
        foreach ($floorplans as $file) {
            $path = $file->storePublicly("home-designs/{$homeDesign->id}/floorplans", 'public');
            Media::query()->create(['property_listing_id' => null, 'builder_project_id' => null, 'home_design_id' => $homeDesign->id, 'file_url' => 'storage/' . ltrim($path, '/'), 'media_type' => 'floorplan', 'is_primary' => false, 'sort_order' => ++$sortOrder]);
        }
        foreach ($documents as $file) {
            $path = $file->storePublicly("home-designs/{$homeDesign->id}/documents", 'public');
            Media::query()->create(['property_listing_id' => null, 'builder_project_id' => null, 'home_design_id' => $homeDesign->id, 'file_url' => 'storage/' . ltrim($path, '/'), 'media_type' => 'document', 'document_category' => $documentCategory, 'is_primary' => false, 'sort_order' => ++$sortOrder]);
        }
        return $this->success($homeDesign->fresh('media'), 'Home design media uploaded successfully.');
    }

    private function validated(Request $request, ?HomeDesign $design = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:180'],
            'category' => ['nullable', 'string', 'max:100'],
            'collection' => ['nullable', 'string', 'max:100'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:30000'],
            'is_featured' => ['nullable', 'boolean'],
            'specifications' => ['nullable', 'array'],
            'features' => ['nullable', 'array', 'max:50'],
            'features.*' => ['string', 'max:120'],
            'construction_information' => ['nullable', 'array'],
            'pricing' => ['nullable', 'array'],
            'service_areas' => ['nullable', 'array'],
            'variants' => ['nullable', 'array', 'max:50'],
            'variants.*' => ['array'],
            'variants.*.id' => ['nullable', 'uuid'],
            'variants.*.name' => ['required', 'string', 'max:150'],
            'variants.*.reference' => ['nullable', 'string', 'max:80'],
            'variants.*.status' => ['nullable', 'in:active,draft,archived'],
            'variants.*.specifications' => ['nullable', 'array'],
            'variants.*.pricing' => ['nullable', 'array'],
            'variants.*.minimum_lot_requirements' => ['nullable', 'array'],
            'variants.*.floorplans' => ['nullable', 'array'],
            'facades' => ['nullable', 'array', 'max:50'],
            'facades.*' => ['array'],
            'facades.*.id' => ['nullable', 'uuid'],
            'facades.*.name' => ['required', 'string', 'max:150'],
            'facades.*.description' => ['nullable', 'string', 'max:5000'],
            'facades.*.architectural_style' => ['nullable', 'string', 'max:120'],
            'facades.*.classification' => ['nullable', 'in:standard,premium'],
            'facades.*.additional_cost' => ['nullable', 'numeric', 'min:0'],
            'facades.*.images' => ['nullable', 'array', 'max:30'],
            'facades.*.images.*' => ['url:http,https', 'max:2048'],
            'facades.*.variant_ids' => ['nullable', 'array', 'max:50'],
            'facades.*.variant_ids.*' => ['uuid'],
            'facades.*.status' => ['nullable', 'in:active,draft,archived'],
            'facades.*.is_primary' => ['nullable', 'boolean'],
            'interior_options' => ['nullable', 'array', 'max:100'],
            'interior_options.*' => ['array'],
            'interior_options.*.id' => ['nullable', 'uuid'],
            'interior_options.*.category' => ['required', 'string', 'max:80'],
            'interior_options.*.name' => ['required', 'string', 'max:150'],
            'interior_options.*.description' => ['nullable', 'string', 'max:5000'],
            'interior_options.*.additional_cost' => ['nullable', 'numeric', 'min:0'],
            'interior_options.*.images' => ['nullable', 'array', 'max:30'],
            'interior_options.*.images.*' => ['url:http,https', 'max:2048'],
            'interior_options.*.variant_ids' => ['nullable', 'array', 'max:50'],
            'interior_options.*.variant_ids.*' => ['uuid'],
            'interior_options.*.status' => ['nullable', 'in:active,draft,archived'],
            'interior_options.*.is_upgrade' => ['nullable', 'boolean'],
            'inclusion_package_ids' => ['nullable', 'array', 'max:50'],
            'inclusion_package_ids.*' => ['uuid'],
        ]);
        if (($data['pricing']['type'] ?? null) === 'contact_builder') {
            $data['pricing']['base_price'] = null;
            $data['pricing']['starting_price'] = null;
            foreach ((array) ($data['variants'] ?? []) as &$variant) {
                if (isset($variant['pricing']) && is_array($variant['pricing'])) {
                    $variant['pricing']['base_price'] = null;
                }
            }
            unset($variant);
        }
        return $data;
    }

    private function syncChildren(HomeDesign $design, Request $request): void
    {
        $contactPricing = data_get($request->input('pricing'), 'type') === 'contact_builder';
        if ($request->has('variants')) {
            $keptIds = [];
            foreach ((array) $request->input('variants') as $variant) {
                if (blank($variant['name'] ?? null)) continue;
                $attributes = [
                    'name' => $variant['name'],
                    'reference' => $variant['reference'] ?? null,
                    'status' => $variant['status'] ?? 'active',
                    'specifications' => $variant['specifications'] ?? null,
                    'pricing' => $contactPricing ? array_merge((array) ($variant['pricing'] ?? []), ['base_price' => null]) : ($variant['pricing'] ?? null),
                    'minimum_lot_requirements' => $variant['minimum_lot_requirements'] ?? null,
                    'floorplans' => $variant['floorplans'] ?? null,
                ];
                $child = $design->variants()->whereKey($variant['id'] ?? null)->first();
                if ($child) {
                    $child->update($attributes);
                } else {
                    $child = $design->variants()->create($attributes);
                }
                $keptIds[] = $child->id;
            }
            $design->variants()->whereNotIn('id', $keptIds ?: [''])->update(['status' => 'archived']);
        }
        if ($request->has('facades')) {
            $keptIds = [];
            foreach ((array) $request->input('facades') as $facade) {
                if (blank($facade['name'] ?? null)) continue;
                $attributes = [
                    'name' => $facade['name'],
                    'description' => $facade['description'] ?? null,
                    'architectural_style' => $facade['architectural_style'] ?? null,
                    'classification' => $facade['classification'] ?? 'standard',
                    'additional_cost' => $facade['additional_cost'] ?? null,
                    'images' => $facade['images'] ?? null,
                    'variant_ids' => $facade['variant_ids'] ?? null,
                    'status' => $facade['status'] ?? 'active',
                    'is_primary' => (bool) ($facade['is_primary'] ?? false),
                ];
                $child = $design->facades()->whereKey($facade['id'] ?? null)->first();
                if ($child) {
                    $child->update($attributes);
                } else {
                    $child = $design->facades()->create($attributes);
                }
                $keptIds[] = $child->id;
            }
            $design->facades()->whereNotIn('id', $keptIds ?: [''])->update(['status' => 'archived', 'is_primary' => false]);
        }
        if ($request->has('interior_options')) {
            $keptIds = [];
            foreach ((array) $request->input('interior_options') as $option) {
                if (blank($option['name'] ?? null) || blank($option['category'] ?? null)) continue;
                $attributes = [
                    'category' => $option['category'],
                    'name' => $option['name'],
                    'description' => $option['description'] ?? null,
                    'additional_cost' => $option['additional_cost'] ?? null,
                    'images' => $option['images'] ?? null,
                    'variant_ids' => $option['variant_ids'] ?? null,
                    'status' => $option['status'] ?? 'active',
                    'is_upgrade' => (bool) ($option['is_upgrade'] ?? false),
                ];
                $child = $design->interiorOptions()->whereKey($option['id'] ?? null)->first();
                if ($child) {
                    $child->update($attributes);
                } else {
                    $child = $design->interiorOptions()->create($attributes);
                }
                $keptIds[] = $child->id;
            }
            $design->interiorOptions()->whereNotIn('id', $keptIds ?: [''])->update(['status' => 'archived']);
        }
        if ($request->has('inclusion_package_ids')) {
            $ids = InclusionPackage::query()
                ->where('organization_id', $design->organization_id)
                ->whereIn('id', collect((array) $request->input('inclusion_package_ids'))->filter()->values())
                ->pluck('id')
                ->all();
            $design->inclusionPackages()->sync($ids);
        }
    }

    private function uniqueSlug(string $value, string $organizationId, ?string $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'home-design';
        $slug = $base;
        $counter = 2;
        while (HomeDesign::query()->where('organization_id', $organizationId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }
        return $slug;
    }

    private function assertOwner(Request $request, HomeDesign $design): void
    {
        abort_unless($design->organization_id === $request->user()->organization_id, 404);
    }

    private function assertCatalogueEntitlement(Request $request): void
    {
        $entitlements = $this->planCapabilities->resolved($request->user());
        if (!$entitlements['active']) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'message' => 'An active subscription is required to create a home design.'], 402));
        }
        if (!($entitlements['features']['home_designs']['enabled'] ?? false)) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_FEATURE_REQUIRED', 'message' => 'Your current plan does not include Home Designs.'], 403));
        }
        $limit = $entitlements['limits']['home_designs'] ?? null;
        if ($limit !== null) {
            // Serialise catalogue writes on the organisation row so two
            // concurrent create/duplicate/restore requests cannot both pass
            // the aggregate capacity check.
            Organization::query()->whereKey($request->user()->organization_id)->lockForUpdate()->first();
        }
        if ($limit !== null && HomeDesign::query()->where('organization_id', $request->user()->organization_id)->where('status', '!=', 'archived')->lockForUpdate()->count() >= $limit) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_HOME_DESIGN_LIMIT_REACHED', 'message' => sprintf('Your plan allows up to %d home designs.', $limit)], 422));
        }
    }

    private function assertVariantEntitlement(Request $request, int $variantCount, ?HomeDesign $editing = null): void
    {
        $feature = $this->planCapabilities->featureByKey($request->user(), 'design_variants');
        if (!($feature['configured'] ?? false)) {
            return;
        }

        if (!($feature['enabled'] ?? false)) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'code' => 'PLAN_FEATURE_REQUIRED',
                'message' => 'Your current plan does not include Home Design Variants.',
            ], 403));
        }

        $limit = $feature['value'] === null ? null : max(0, (int) $feature['value']);
        if ($limit !== null) {
            $existingCount = HomeDesignVariant::query()
                ->whereHas('homeDesign', fn ($design) => $design->where('organization_id', $request->user()->organization_id))
                ->where('status', '!=', 'archived')
                ->when($editing, fn ($variants) => $variants->where('home_design_id', '!=', $editing->id))
                ->count();
            if ($existingCount + $variantCount <= $limit) {
                return;
            }

            throw new HttpResponseException(response()->json([
                'success' => false,
                'code' => 'PLAN_VARIANT_LIMIT_REACHED',
                'message' => sprintf('Your plan allows up to %d home design variants.', $limit),
            ], 422));
        }
    }

    private function recordApprovalEvent(HomeDesign $design, string $userId, string $action, ?string $fromStatus, ?string $toStatus, ?string $reason = null): void
    {
        HomeDesignApprovalEvent::create(['home_design_id' => $design->id, 'user_id' => $userId, 'action' => $action, 'from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason]);
    }
}
