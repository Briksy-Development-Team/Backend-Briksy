<?php

namespace App\Http\Controllers\Api\Admin;

use App\Rules\AustralianPostcode;
use App\Http\Controllers\Api\Controller;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderEnquiry;
use App\Models\BuilderHouseLandPackage;
use App\Models\BuilderProfile;
use App\Models\HomeDesign;
use App\Models\HomeDesignVariant;
use App\Models\Media;
use App\Models\BuilderEnquiryEvent;
use App\Models\BuilderEnquiryCommunication;
use App\Models\BuilderCatalogueApprovalEvent;
use App\Models\PropertyListing;
use App\Models\User;
use App\Services\PublicMediaEntitlementService;
use App\Support\Business\PlanCapabilityResolver;
use App\Support\Properties\PropertyWorkflow;
use App\Rules\AustralianState;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class BuilderMarketplaceController extends Controller
{
    public function __construct(private readonly PublicMediaEntitlementService $mediaEntitlements, private readonly PlanCapabilityResolver $planCapabilities) {}

    public function profile(Request $request)
    {
        $profile = BuilderProfile::query()->firstOrCreate(
            ['organization_id' => $request->user()->organization_id],
            ['verification_status' => 'unverified', 'is_published' => false],
        );
        $profile->setAttribute(
            'public_profile_enabled',
            $this->planCapabilities->organizationFeatureEnabled($request->user()->organization, 'business_profile'),
        );
        return $this->success($profile->load('media'), 'Builder profile retrieved successfully.');
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'tagline' => ['nullable', 'string', 'max:180'],
            'short_introduction' => ['nullable', 'string', 'max:2000'],
            'company_description' => ['nullable', 'string', 'max:2500'],
            'specialisations' => ['nullable', 'array', 'max:30'],
            'specialisations.*' => ['string', 'max:120'],
            'service_areas' => ['nullable', 'array', 'max:1000'],
            'service_areas.*' => ['string', 'max:150'],
            'brand_colours' => ['nullable', 'array'],
            'brand_colours.*' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:500'],
            'google_reviews_url' => ['nullable', 'url', 'max:1000'],
            'social_links' => ['nullable', 'array'],
            'social_links.*' => ['nullable', 'url:http,https', 'max:500'],
            'abn' => ['nullable', 'string', 'max:20'],
            'acn' => ['nullable', 'string', 'max:20'],
            'licence_number' => ['nullable', 'string', 'max:80'],
            'years_in_business' => ['nullable', 'integer', 'min:0', 'max:200'],
            'faqs' => ['nullable', 'array', 'max:50'],
        ]);
        $areaLimit = $this->planCapabilities->resolved($request->user())['limits']['service_areas'] ?? null;
        if ($areaLimit !== null && count($data['service_areas'] ?? []) > (int) $areaLimit) {
            throw ValidationException::withMessages(['service_areas' => sprintf('Your plan allows up to %d service areas. You have entered %d.', $areaLimit, count($data['service_areas']))]);
        }

        // Builder profiles are published directly when the current plan
        // includes the public business profile capability. There is no
        // super-admin review step for this profile type.
        $organization = $request->user()->organization;
        $canPublish = $organization !== null
            && $this->planCapabilities->organizationFeatureEnabled($organization, 'business_profile');
        $data['verification_status'] = $canPublish ? 'verified' : 'unverified';
        $data['is_published'] = $canPublish;

        $profile = BuilderProfile::query()->updateOrCreate(
            ['organization_id' => $request->user()->organization_id],
            $data,
        );
        return $this->success($profile, 'Builder profile updated successfully.');
    }

    public function uploadProfileDocuments(Request $request)
    {
        $profile = BuilderProfile::query()->where('organization_id', $request->user()->organization_id)->firstOrFail();
        $request->validate([
            'documents' => ['required', 'array', 'max:10'],
            'documents.*' => ['file', 'mimes:pdf,doc,docx', 'max:51200'],
            'document_category' => ['nullable', 'in:general,information_pack,design_brochure,collection_brochure,standard_inclusions,upgrade_package,technical_specification'],
        ]);

        $this->mediaEntitlements->assertUploadAllowed($request->user()->organization, 'project', 'document', $profile->media()->where('media_type', 'document')->count(), count((array) $request->file('documents', [])));
        $sortOrder = (int) ($profile->media()->max('sort_order') ?? 0);
        foreach ((array) $request->file('documents', []) as $file) {
            $path = $file->storePublicly("builder-profiles/{$profile->id}/documents", 'public');
            Media::query()->create([
                'property_listing_id' => null,
                'builder_project_id' => null,
                'home_design_id' => null,
                'builder_profile_id' => $profile->id,
                'file_url' => 'storage/' . ltrim($path, '/'),
                'media_type' => 'document',
                'document_category' => $request->input('document_category', 'general'),
                'is_primary' => false,
                'sort_order' => ++$sortOrder,
            ]);
        }

        return $this->success($profile->fresh('media'), 'Builder documents uploaded successfully.');
    }

    public function submitProfile(Request $request)
    {
        $profile = BuilderProfile::query()->where('organization_id', $request->user()->organization_id)->firstOrFail();
        $profile->update(['verification_status' => 'pending', 'is_published' => false]);
        return $this->success($profile, 'Builder profile submitted for review.');
    }

    public function displayHomes(Request $request)
    {
        $items = BuilderDisplayHome::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['homeDesign', 'variant'])
            ->latest()
            ->paginate(max(1, min($request->integer('per_page', 20), 100)));
        return $this->paginated($items, $items, 'Display homes retrieved successfully.');
    }

    public function showDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        return $this->success($displayHome->load(['organization', 'homeDesign', 'variant', 'media', 'approvalEvents.user']), 'Display home retrieved successfully.');
    }

    public function storeDisplayHome(Request $request)
    {
        $this->assertCatalogueEntitlement($request, 'display_homes', 'Display Homes');
        $data = $this->displayHomeData($request);
        $this->assertLinkedDesigns($data, $request->user()->organization_id);
        $data['organization_id'] = $request->user()->organization_id;
        $data['slug'] = $this->uniqueDisplayHomeSlug($data['slug'] ?? $data['name'], $data['organization_id']);
        $data['status'] = 'draft';
        return $this->created(BuilderDisplayHome::create($data), 'Display home created successfully.');
    }

    public function updateDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        $data = $this->displayHomeData($request);
        $this->assertLinkedDesigns($data, $request->user()->organization_id);
        if (array_key_exists('slug', $data)) {
            $data['slug'] = $this->uniqueDisplayHomeSlug($data['slug'] ?: $data['name'], $displayHome->organization_id, $displayHome->id);
        }
        $displayHome->update($data);
        return $this->success($displayHome->fresh(['homeDesign', 'variant']), 'Display home updated successfully.');
    }

    public function uploadDisplayHomeMedia(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        return $this->uploadCatalogueMedia($request, $displayHome, 'builder_display_home_id', "display-homes/{$displayHome->id}");
    }

    public function archiveDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'archived']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'archived', $fromStatus, $displayHome->status);
        return $this->success([], 'Display home archived successfully.');
    }

    public function publishDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'published']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'published', $fromStatus, $displayHome->status);
        return $this->success($displayHome, 'Display home published successfully.');
    }

    public function restoreDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $this->assertOwner($request, $displayHome->organization_id);
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'draft']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'restored', $fromStatus, $displayHome->status);
        return $this->success([], 'Display home restored as a draft.');
    }

    public function packages(Request $request)
    {
        $items = BuilderHouseLandPackage::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['homeDesign', 'variant'])
            ->latest()
            ->paginate(max(1, min($request->integer('per_page', 20), 100)));
        return $this->paginated($items, $items, 'House and land packages retrieved successfully.');
    }

    public function showPackage(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        return $this->success($package->load(['organization', 'homeDesign', 'variant', 'landPropertyListing', 'media', 'approvalEvents.user']), 'House and land package retrieved successfully.');
    }

    public function storePackage(Request $request)
    {
        $this->assertCatalogueEntitlement($request, 'house_land_packages', 'House & Land Packages');
        $data = $this->packageData($request);
        $this->assertLinkedDesigns($data, $request->user()->organization_id);
        $this->assertLinkedLandListing($data, $request->user()->organization_id);
        $data['organization_id'] = $request->user()->organization_id;
        $data['slug'] = $this->uniquePackageSlug($data['slug'] ?? $data['name'], $data['organization_id']);
        // The column defaults to "contact_builder", which hides the price.
        $data['pricing_status'] ??= isset($data['total_price']) ? 'fixed' : 'contact_builder';
        $data['status'] = 'draft';
        return $this->created(BuilderHouseLandPackage::create($data), 'House and land package created successfully.');
    }

    public function updatePackage(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        $data = $this->packageData($request);
        $this->assertLinkedDesigns($data, $request->user()->organization_id);
        $this->assertLinkedLandListing($data, $request->user()->organization_id);
        if (array_key_exists('slug', $data)) {
            $data['slug'] = $this->uniquePackageSlug($data['slug'] ?: $data['name'], $package->organization_id, $package->id);
        }
        $package->update($data);
        return $this->success($package->fresh(['homeDesign', 'variant']), 'House and land package updated successfully.');
    }

    public function uploadPackageMedia(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        return $this->uploadCatalogueMedia($request, $package, 'builder_house_land_package_id', "house-land-packages/{$package->id}");
    }

    public function archivePackage(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        $fromStatus = $package->status;
        $package->update(['status' => 'archived']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'archived', $fromStatus, $package->status);
        return $this->success([], 'House and land package archived successfully.');
    }

    public function publishPackage(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        $fromStatus = $package->status;
        $package->update(['status' => 'published']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'published', $fromStatus, $package->status);
        return $this->success($package, 'House and land package published successfully.');
    }

    public function restorePackage(Request $request, BuilderHouseLandPackage $package)
    {
        $this->assertOwner($request, $package->organization_id);
        $fromStatus = $package->status;
        $package->update(['status' => 'draft']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'restored', $fromStatus, $package->status);
        return $this->success([], 'House and land package restored as a draft.');
    }

    public function enquiries(Request $request)
    {
        $items = BuilderEnquiry::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['homeDesign', 'displayHome', 'houseLandPackage', 'organization', 'assignedTo', 'events.user', 'communications.user'])
            ->tap(fn ($query) => $this->applyEnquiryFilters($query, $request))
            ->latest()
            ->paginate(max(1, min($request->integer('per_page', 20), 100)));
        return $this->paginated($items, $items, 'Builder enquiries retrieved successfully.');
    }

    public function exportEnquiries(Request $request)
    {
        $query = BuilderEnquiry::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['homeDesign', 'displayHome', 'houseLandPackage'])
            ->tap(fn ($builder) => $this->applyEnquiryFilters($builder, $request))
            ->latest();
        return $this->streamEnquiryCsv($query);
    }

    public function updateEnquiry(Request $request, BuilderEnquiry $enquiry)
    {
        $this->assertOwner($request, $enquiry->organization_id);
        $data = $request->validate([
            'status' => ['required', 'in:new,contacted,consultation_scheduled,quotation_in_progress,quotation_provided,qualified,converted,closed,lost'],
            'message' => ['nullable', 'string', 'max:10000'],
            'internal_notes' => ['nullable', 'string', 'max:20000'],
            'assigned_to' => ['nullable', 'uuid'],
            'follow_up_at' => ['nullable', 'date'],
        ]);
        if (!empty($data['assigned_to'])) {
            abort_unless(User::query()->whereKey($data['assigned_to'])->where('organization_id', $request->user()->organization_id)->exists(), 422, 'The selected staff member does not belong to this organisation.');
        }
        $oldStatus = $enquiry->status;
        if ($data['status'] === 'contacted' && !$enquiry->contacted_at) $data['contacted_at'] = now();
        if ($data['status'] === 'closed') $data['closed_at'] = now();
        $enquiry->update($data);
        if ($oldStatus !== $enquiry->status) {
            BuilderEnquiryEvent::create(['builder_enquiry_id' => $enquiry->id, 'user_id' => $request->user()->id, 'event_type' => 'status_changed', 'from_status' => $oldStatus, 'to_status' => $enquiry->status, 'note' => $data['internal_notes'] ?? null]);
        } elseif (array_key_exists('internal_notes', $data) || array_key_exists('assigned_to', $data) || array_key_exists('follow_up_at', $data)) {
            BuilderEnquiryEvent::create(['builder_enquiry_id' => $enquiry->id, 'user_id' => $request->user()->id, 'event_type' => 'workflow_updated', 'note' => $data['internal_notes'] ?? null, 'metadata' => ['assigned_to' => $enquiry->assigned_to, 'follow_up_at' => $enquiry->follow_up_at?->toIso8601String()]]);
        }
        return $this->success($enquiry->fresh(['homeDesign', 'displayHome', 'houseLandPackage', 'assignedTo', 'events.user', 'communications.user']), 'Builder enquiry updated successfully.');
    }

    public function storeCommunication(Request $request, BuilderEnquiry $enquiry)
    {
        $this->assertOwner($request, $enquiry->organization_id);
        $data = $request->validate([
            'channel' => ['required', 'in:email,phone,sms,meeting,note'],
            'direction' => ['required', 'in:inbound,outbound,internal'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $communication = BuilderEnquiryCommunication::create([
            ...$data,
            'builder_enquiry_id' => $enquiry->id,
            'user_id' => $request->user()->id,
            'occurred_at' => $data['occurred_at'] ?? now(),
        ]);
        BuilderEnquiryEvent::create([
            'builder_enquiry_id' => $enquiry->id,
            'user_id' => $request->user()->id,
            'event_type' => 'communication_logged',
            'note' => $communication->body,
            'metadata' => ['channel' => $communication->channel, 'direction' => $communication->direction],
        ]);
        return $this->created($communication->load('user'), 'Enquiry communication logged successfully.');
    }

    private function displayHomeData(Request $request): array
    {
        $data = $request->validate([
            'home_design_id' => ['nullable', 'uuid'],
            'variant_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:180'],
            'display_village' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:250'],
            'suburb' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'opening_hours' => ['nullable', 'array'],
            'appointment_required' => ['nullable', 'boolean'],
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
            'accessibility_information' => ['nullable', 'string', 'max:2000'],
            'is_temporarily_closed' => ['nullable', 'boolean'],
            'availability_status' => ['nullable', 'in:available,temporarily_closed,closed'],
            'description' => ['nullable', 'string', 'max:10000'],
            'images' => ['nullable', 'array', 'max:50'],
            'images.*' => ['url:http,https', 'max:2048'],
        ], ['images.*.url' => 'Each image URL must be a full web address, such as https://example.com/photo.jpg.']);
        $data['state'] = AustralianState::normalize($data['state'] ?? null);
        return $data;
    }

    private function applyEnquiryFilters($query, Request $request): void
    {
        if ($request->boolean('urgent')) $query->where('is_urgent', true);
        if ($request->filled('status')) $query->whereIn('status', array_filter(explode(',', $request->string('status')->toString()), fn ($value) => in_array($value, ['new', 'contacted', 'consultation_scheduled', 'quotation_in_progress', 'quotation_provided', 'qualified', 'converted', 'closed', 'lost'], true)));
        if ($request->filled('enquiry_type')) $query->where('enquiry_type', $request->string('enquiry_type')->toString());
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")->orWhere('mobile_number', 'like', "%{$term}%"));
        }
    }

    private function streamEnquiryCsv($query)
    {
        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['created_at', 'name', 'email', 'mobile_number', 'enquiry_type', 'is_urgent', 'status', 'home_design', 'display_home', 'house_land_package', 'land_status', 'budget', 'timeline', 'message']);
            foreach ($query->cursor() as $enquiry) {
                fputcsv($output, [$enquiry->created_at, $enquiry->name, $enquiry->email, $enquiry->mobile_number, $enquiry->enquiry_type, $enquiry->is_urgent ? 'yes' : 'no', $enquiry->status, $enquiry->homeDesign?->name, $enquiry->displayHome?->name, $enquiry->houseLandPackage?->name, $enquiry->land_status, $enquiry->budget, $enquiry->timeline, $enquiry->message]);
            }
            fclose($output);
        }, 'builder-enquiries-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function packageData(Request $request): array
    {
        $data = $request->validate([
            'home_design_id' => ['nullable', 'uuid'],
            'variant_id' => ['nullable', 'uuid'],
            'land_property_listing_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:180'],
            'estate_name' => ['nullable', 'string', 'max:150'],
            'lot_number' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:250'],
            'suburb' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', new AustralianState],
            'postcode' => ['nullable', new AustralianPostcode],
            'land_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'house_area_sqm' => ['nullable', 'numeric', 'min:0'],
            'land_price' => ['nullable', 'numeric', 'min:0'],
            'house_price' => ['nullable', 'numeric', 'min:0'],
            'total_price' => ['nullable', 'numeric', 'min:0'],
            'estimated_additional_costs' => ['nullable', 'numeric', 'min:0'],
            'construction_status' => ['nullable', 'in:proposed,under_construction,completed'],
            'availability_status' => ['nullable', 'in:available,sold,reserved,unavailable'],
            'pricing_status' => ['nullable', 'in:fixed,from,contact_builder'],
            'pricing_disclaimer' => ['nullable', 'string', 'max:2000'],
            'inclusions' => ['nullable', 'array', 'max:100'],
            'description' => ['nullable', 'string', 'max:10000'],
            'images' => ['nullable', 'array', 'max:50'],
            'images.*' => ['url:http,https', 'max:2048'],
        ], ['images.*.url' => 'Each image URL must be a full web address, such as https://example.com/photo.jpg.']);
        $data['state'] = AustralianState::normalize($data['state'] ?? null);
        return $data;
    }

    private function uploadCatalogueMedia(Request $request, object $catalogue, string $foreignKey, string $directory)
    {
        $request->validate([
            'images' => ['nullable', 'array', 'max:50'],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:102400'],
            'videos' => ['nullable', 'array', 'max:20'],
            'videos.*' => ['file', 'mimetypes:video/mp4,video/quicktime,video/webm', 'max:1048576'],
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
        $organization = $request->user()->organization;
        // A fresh query each time: where() on one relation adds up, which made
        // every count after the first come out as zero.
        $this->mediaEntitlements->assertUploadAllowed($organization, 'project', 'image', $catalogue->media()->where('media_type', 'image')->count(), count($images) + count($floorplans));
        $this->mediaEntitlements->assertUploadAllowed($organization, 'project', 'video', $catalogue->media()->where('media_type', 'video')->count(), count($videos));
        $this->mediaEntitlements->assertVideoLength($organization, $videos);
        $this->mediaEntitlements->assertUploadAllowed($organization, 'project', 'document', $catalogue->media()->where('media_type', 'document')->count(), count($documents));
        $sortOrder = (int) ($catalogue->media()->max('sort_order') ?? 0);
        $hasPrimary = $catalogue->media()->where('media_type', 'image')->where('is_primary', true)->exists();
        $documentCategory = $request->input('document_category', 'general');
        $create = function ($file, string $type, bool $primary = false) use ($catalogue, $foreignKey, &$sortOrder, $directory, $documentCategory): void {
            $path = $file->storePublicly($directory . '/' . $type, 'public');
            Media::query()->create(['property_listing_id' => null, 'builder_project_id' => null, 'home_design_id' => null, $foreignKey => $catalogue->id, 'file_url' => 'storage/' . ltrim($path, '/'), 'media_type' => $type, 'document_category' => $type === 'document' ? $documentCategory : null, 'is_primary' => $primary, 'sort_order' => ++$sortOrder]);
        };
        foreach ($images as $file) { $create($file, 'image', !$hasPrimary); $hasPrimary = true; }
        foreach ($videos as $file) { $create($file, 'video'); }
        foreach ($floorplans as $file) { $create($file, 'floorplan'); }
        foreach ($documents as $file) { $create($file, 'document'); }
        return $this->success($catalogue->fresh('media'), 'Catalogue media uploaded successfully.');
    }

    private function uniquePackageSlug(string $value, string $organizationId, ?string $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'house-land-package';
        $slug = $base;
        $counter = 2;
        while (BuilderHouseLandPackage::query()->where('organization_id', $organizationId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $counter++;
        }
        return $slug;
    }

    private function uniqueDisplayHomeSlug(string $value, string $organizationId, ?string $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'display-home';
        $slug = $base;
        $counter = 2;
        while (BuilderDisplayHome::query()->where('organization_id', $organizationId)->where('slug', $slug)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $counter++;
        }
        return $slug;
    }

    private function recordCatalogueEvent(object $catalogue, string $userId, string $action, ?string $fromStatus, ?string $toStatus, ?string $reason = null): void
    {
        BuilderCatalogueApprovalEvent::create(['catalogue_type' => $catalogue::class, 'catalogue_id' => $catalogue->id, 'user_id' => $userId, 'action' => $action, 'from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason]);
    }

    private function assertLinkedDesigns(array $data, string $organizationId): void
    {
        $design = null;
        if (!empty($data['home_design_id'])) {
            $design = HomeDesign::query()->whereKey($data['home_design_id'])->where('organization_id', $organizationId)->first();
            abort_unless($design, 422, 'The selected Home Design does not belong to this organisation.');
        }
        if (!empty($data['variant_id'])) {
            abort_unless($design && HomeDesignVariant::query()->whereKey($data['variant_id'])->where('home_design_id', $design->id)->exists(), 422, 'The selected variant is not linked to the selected Home Design.');
        }
    }

    private function assertLinkedLandListing(array $data, string $organizationId): void
    {
        if (empty($data['land_property_listing_id'])) {
            return;
        }

        $listing = PropertyListing::query()
            ->whereKey($data['land_property_listing_id'])
            ->where('org_id', $organizationId)
            ->where('status', PropertyWorkflow::STATUS_PUBLISHED)
            ->first();

        abort_unless($listing, 422, 'The selected land listing does not belong to this organisation or is not published.');
        abort_unless(
            !in_array((string) $listing->transaction_status, ['sold', 'leased', 'withdrawn', 'unavailable'], true),
            422,
            'The selected land listing is no longer available.'
        );
    }

    private function assertOwner(Request $request, string $organizationId): void
    {
        abort_unless($organizationId === $request->user()->organization_id, 404);
    }

    private function assertCatalogueEntitlement(Request $request, string $key, string $label): void
    {
        $entitlements = $this->planCapabilities->resolved($request->user());
        if (!$entitlements['active']) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'message' => 'An active subscription is required to create ' . strtolower($label) . '.'], 402));
        }
        if (!($entitlements['features'][$key]['enabled'] ?? false)) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_FEATURE_REQUIRED', 'message' => 'Your current plan does not include ' . $label . '.'], 403));
        }
        $model = $key === 'display_homes' ? BuilderDisplayHome::class : BuilderHouseLandPackage::class;
        $limit = (int) ($entitlements['limits'][$key] ?? 0);
        if ($limit > 0 && $model::query()->where('organization_id', $request->user()->organization_id)->where('status', '!=', 'archived')->count() >= $limit) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'PLAN_CATALOGUE_LIMIT_REACHED', 'message' => sprintf('Your plan allows up to %d %s.', $limit, strtolower($label))], 422));
        }
    }
}
