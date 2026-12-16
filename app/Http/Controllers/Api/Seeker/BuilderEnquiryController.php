<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Models\BuilderEnquiry;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\HomeDesign;
use App\Models\HomeDesignFacade;
use App\Models\HomeDesignInteriorOption;
use App\Models\HomeDesignVariant;
use App\Models\InclusionPackage;
use App\Models\Organization;
use App\Services\BuilderAnalyticsService;
use App\Services\NotificationService;
use App\Support\Properties\PropertyWorkflow;
use App\Rules\AustralianMobile;
use Illuminate\Http\Request;

class BuilderEnquiryController extends Controller
{
    public function __construct(
        private readonly BuilderAnalyticsService $analytics,
        private readonly NotificationService $notifications,
    ) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'organization_id' => ['required', 'uuid', 'exists:organizations,id'],
            'home_design_id' => ['nullable', 'uuid', 'exists:home_designs,id'],
            'variant_id' => ['nullable', 'uuid', 'exists:home_design_variants,id'],
            'facade_id' => ['nullable', 'uuid', 'exists:home_design_facades,id'],
            'interior_option_ids' => ['nullable', 'array'],
            'interior_option_ids.*' => ['uuid', 'exists:home_design_interior_options,id'],
            'inclusion_package_ids' => ['nullable', 'array'],
            'inclusion_package_ids.*' => ['uuid', 'exists:inclusion_packages,id'],
            'display_home_id' => ['nullable', 'uuid', 'exists:builder_display_homes,id'],
            'house_land_package_id' => ['nullable', 'uuid', 'exists:builder_house_land_packages,id'],
            'enquiry_type' => ['nullable', 'in:general_builder,home_design,request_quotation,display_home,display_home_appointment,house_land_package,information_pack,customisation_consultation,knockdown_rebuild'],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255'],
            'mobile_number' => ['nullable', 'string', 'max:30', new AustralianMobile],
            'preferred_contact_method' => ['nullable', 'in:email,phone,sms'],
            // Keep older mobile clients compatible; the current web builder flow sends and requires this value in the UI.
            'privacy_acknowledged' => ['sometimes', 'accepted'],
            'land_status' => ['nullable', 'string', 'max:100'],
            'budget' => ['nullable', 'string', 'max:100'],
            'timeline' => ['nullable', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:10000'],
            'is_urgent' => ['sometimes', 'boolean'],
            'preferences' => ['nullable', 'array'],
            'selection_snapshot' => ['nullable', 'array'],
        ]);
        $organization = Organization::query()
            ->with(['organizationType', 'builderProfile'])
            ->findOrFail($data['organization_id']);
        abort_unless($this->publicBuilderOrganization($organization), 404);
        $design = !empty($data['home_design_id'])
            ? HomeDesign::query()->whereKey($data['home_design_id'])->where('organization_id', $data['organization_id'])->where('status', PropertyWorkflow::STATUS_PUBLISHED)->firstOrFail()
            : null;
        $variant = null;
        if (!empty($data['variant_id'])) {
            abort_unless($design, 422, 'A design variant must be linked to a published home design.');
            $variant = HomeDesignVariant::query()->whereKey($data['variant_id'])->where('home_design_id', $design->id)->where('status', 'active')->first();
            abort_unless($variant, 422, 'The selected design variant is not valid.');
        }
        $facade = null;
        if (!empty($data['facade_id'])) {
            abort_unless($design, 422, 'A facade must be linked to a published home design.');
            $facade = HomeDesignFacade::query()->whereKey($data['facade_id'])->where('home_design_id', $design->id)->where('status', 'active')->firstOrFail();
            abort_unless($this->optionSupportsVariant($facade->variant_ids, $data['variant_id'] ?? null), 422, 'The selected facade is not available for this variant.');
        } elseif ($design) {
            $availableFacades = $design->facades()
                ->where('status', 'active')
                ->get()
                ->filter(fn (HomeDesignFacade $candidate): bool => $this->optionSupportsVariant($candidate->variant_ids, $data['variant_id'] ?? null))
                ->values();
            if ($availableFacades->count() === 1) {
                $facade = $availableFacades->first();
            }
        }
        if (!empty($data['interior_option_ids'])) {
            abort_unless($design, 422, 'Interior options must be linked to a published home design.');
            $options = HomeDesignInteriorOption::query()->where('home_design_id', $design->id)->where('status', 'active')->whereIn('id', $data['interior_option_ids'])->get();
            abort_unless($options->count() === count(array_unique($data['interior_option_ids'])), 422, 'One or more selected interior options are not available.');
            abort_unless($options->every(fn (HomeDesignInteriorOption $option): bool => $this->optionSupportsVariant($option->variant_ids, $data['variant_id'] ?? null)), 422, 'One or more interior options are not available for this variant.');
        } else {
            $options = collect();
        }
        if (!empty($data['inclusion_package_ids'])) {
            abort_unless($design, 422, 'Inclusion packages must be linked to a published home design.');
            $packages = $design->inclusionPackages()->where('inclusion_packages.status', 'active')->whereIn('inclusion_packages.id', $data['inclusion_package_ids'])->get();
            abort_unless($packages->count() === count(array_unique($data['inclusion_package_ids'])), 422, 'One or more selected inclusion packages are not available.');
        } else {
            $packages = collect();
        }
        if (!empty($data['display_home_id'])) {
            $displayHome = BuilderDisplayHome::query()->whereKey($data['display_home_id'])->where('organization_id', $data['organization_id'])->where('status', 'published')->with('homeDesign')->firstOrFail();
            abort_unless(!$displayHome->homeDesign || $displayHome->homeDesign->status === PropertyWorkflow::STATUS_PUBLISHED, 404);
            if (!empty($data['home_design_id'])) abort_unless(!$displayHome->home_design_id || $displayHome->home_design_id === $data['home_design_id'], 422, 'The selected display home is not linked to this design.');
        }
        if (!empty($data['house_land_package_id'])) {
            $package = BuilderHouseLandPackage::query()->whereKey($data['house_land_package_id'])->where('organization_id', $data['organization_id'])->where('status', 'published')->whereIn('availability_status', ['available', 'reserved'])->with(['homeDesign', 'landPropertyListing'])->firstOrFail();
            abort_unless(!$package->homeDesign || $package->homeDesign->status === PropertyWorkflow::STATUS_PUBLISHED, 404);
            abort_unless(!$package->landPropertyListing || ($package->landPropertyListing->status === PropertyWorkflow::STATUS_PUBLISHED && !in_array((string) $package->landPropertyListing->transaction_status, ['sold', 'leased', 'withdrawn', 'unavailable'], true)), 404);
            if (!empty($data['home_design_id'])) abort_unless(!$package->home_design_id || $package->home_design_id === $data['home_design_id'], 422, 'The selected package is not linked to this design.');
        }
        $data['enquiry_type'] ??= $design ? 'home_design' : (!empty($data['display_home_id']) ? 'display_home' : (!empty($data['house_land_package_id']) ? 'house_land_package' : 'general_builder'));
        if ($design) {
            $basePrice = data_get($design->pricing, 'starting_price', data_get($design->pricing, 'base_price'));
            $variantPrice = $variant ? data_get($variant->pricing, 'additional_cost', data_get($variant->pricing, 'price')) : null;
            $facadePrice = isset($facade) && $facade ? $facade->additional_cost : null;
            $interiorTotal = $options->sum(fn (HomeDesignInteriorOption $option): float => (float) ($option->additional_cost ?? 0));
            $packageTotal = $packages->sum(fn (InclusionPackage $package): float => (float) ($package->price ?? 0));
            $data['selection_snapshot'] = [
                'captured_at' => now()->toIso8601String(),
                'home_design' => ['id' => $design->id, 'name' => $design->name, 'reference' => $design->reference, 'pricing' => $design->pricing, 'specifications' => $design->specifications],
                'variant' => isset($variant) && $variant ? ['id' => $variant->id, 'name' => $variant->name, 'reference' => $variant->reference, 'pricing' => $variant->pricing] : null,
                'facade' => isset($facade) && $facade ? ['id' => $facade->id, 'name' => $facade->name, 'classification' => $facade->classification, 'additional_cost' => $facade->additional_cost] : null,
                'interior_options' => $options->map(fn (HomeDesignInteriorOption $option): array => ['id' => $option->id, 'category' => $option->category, 'name' => $option->name, 'additional_cost' => $option->additional_cost])->values()->all(),
                'inclusion_packages' => $packages->map(fn (InclusionPackage $package): array => ['id' => $package->id, 'name' => $package->name, 'price' => $package->price, 'type' => $package->type])->values()->all(),
                'pricing_summary' => [
                    'base_price' => $basePrice,
                    'variant_additional_cost' => $variantPrice,
                    'facade_additional_cost' => $facadePrice,
                    'interior_options_total' => $interiorTotal,
                    'inclusion_packages_total' => $packageTotal,
                    'known_total' => collect([$basePrice, $variantPrice, $facadePrice])->filter(fn ($value) => is_numeric($value))->sum() + $interiorTotal + $packageTotal,
                    'pricing_disclaimer' => 'This is a captured indicative selection only. Final pricing requires builder confirmation and site assessment.',
                ],
            ];
        }
        $enquiry = BuilderEnquiry::create($data);
        $enquiry->load(['displayHome', 'houseLandPackage']);
        $entities = array_intersect_key($data, array_flip(['home_design_id', 'display_home_id', 'house_land_package_id']));
        $this->analytics->record($request, $data['organization_id'], 'builder_enquiry_submitted', $entities, ['enquiry_id' => $enquiry->id, 'enquiry_type' => $data['enquiry_type']]);
        $typedEvent = match ($data['enquiry_type']) {
            'request_quotation' => 'builder_quotation_request',
            'display_home_appointment' => 'display_home_appointment_request',
            'information_pack' => 'information_pack_request',
            default => null,
        };
        if ($typedEvent) $this->analytics->record($request, $data['organization_id'], $typedEvent, $entities, ['enquiry_id' => $enquiry->id]);
        $source = $design?->name
            ?? $enquiry->displayHome?->name
            ?? $enquiry->houseLandPackage?->name
            ?? 'builder profile';
        $this->notifications->notifyAdminsForOrganisation(
            $data['organization_id'],
            $this->notifications->buildPayload(
                'builder_enquiry_received',
                'New builder enquiry received',
                sprintf('%s submitted a %s enquiry about %s.', $enquiry->name, str_replace('_', ' ', (string) $enquiry->enquiry_type), $source),
                BuilderEnquiry::class,
                $enquiry->id,
                '/admin/builder-enquiries/' . $enquiry->id,
                'normal',
                null,
                $data['organization_id'],
                'project.view',
            ),
            'New builder enquiry received',
            'View enquiry',
        );
        if ($request->user('sanctum')) {
            $this->notifications->notifyUser(
                $request->user('sanctum'),
                $this->notifications->buildPayload(
                    'builder_enquiry_submitted',
                    'Your builder enquiry was sent',
                    sprintf('Your enquiry about %s was sent successfully.', $source),
                    BuilderEnquiry::class,
                    $enquiry->id,
                    '/profile/enquiries',
                    'normal',
                    $request->user('sanctum')->id,
                    $data['organization_id'],
                ),
                'Your Briksy builder enquiry was sent',
                'View enquiries',
            );
        }
        return $this->created($enquiry, 'Your builder enquiry has been sent successfully.');
    }

    private function optionSupportsVariant(?array $variantIds, ?string $variantId): bool
    {
        if (!$variantId || empty($variantIds)) return true;
        return in_array($variantId, $variantIds, true);
    }

    private function publicBuilderOrganization(Organization $organization): bool
    {
        return ($organization->organizationType?->is_active ?? false)
            && $organization->organizationType?->capability_profile === 'builder'
            && (!$organization->builderProfile || (bool) $organization->builderProfile->is_published);
    }
}
