<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Seeker\OrganizationIndexRequest;
use App\Http\Resources\Seeker\OrganizationResource;
use App\Models\Organization;
use App\Models\BuilderProject;
use App\Models\HomeDesign;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\BuilderAnalyticsEvent;
use App\Models\Favorite;
use App\Models\ServiceCategory;
use App\Models\SubscriptionAddon;
use App\Models\VisitorLog;
use App\Services\BuilderAnalyticsService;
use App\Support\Properties\PropertyWorkflow;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class OrganizationSearchController extends Controller
{
    public function __construct(private readonly BuilderAnalyticsService $builderAnalytics) {}

    public function index(OrganizationIndexRequest $request)
    {
        $query = Organization::query()
            ->whereHas('organizationType', fn ($typeQuery) => $typeQuery->where('is_active', true))
            ->where(function ($organizationQuery): void {
                $organizationQuery
                    ->whereDoesntHave('organizationType', fn ($typeQuery) => $typeQuery->where('capability_profile', 'builder'))
                    ->orWhere(function ($builderQuery): void {
                        $builderQuery
                            ->whereHas('organizationType', fn ($typeQuery) => $typeQuery->where('capability_profile', 'builder'))
                            ->where(function ($profileQuery): void {
                                $profileQuery
                                    ->whereDoesntHave('builderProfile')
                                ->orWhereHas('builderProfile', fn ($profile) => $profile->where('is_published', true))
                                ->orWhereHas('propertyListings', fn ($property) => $property->visibleToSeekers());
                            });
                    });
            })
            ->with(['organizationType', 'builderProfile.media', 'publicAgentProfiles.user', 'publicAgentProfiles.agentType', 'publicAgentProfiles.media', 'publicAgentProfiles' => fn ($profileQuery) => $profileQuery->withCount('properties'), 'currentSubscription.plan', 'currentSubscription.addons.addon', 'services.serviceCategory', 'services.media', 'ownedServices.serviceCategory', 'ownedServices.media', 'serviceGroups']);

        if ($viewerId = $request->user('sanctum')?->id) {
            $query->withExists(['favorites as is_favourite' => fn ($favoriteQuery) => $favoriteQuery->where('user_id', $viewerId)]);
        }

        ApiQueryBuilder::applySearch($query, $request->search(), ['name', 'slug', 'abn', 'address', 'state', 'postcode', 'contact_email']);

        if ($request->filled('type')) {
            $query->whereHas('organizationType', fn ($typeQuery) => $typeQuery->where('slug', $request->string('type')->toString()));
        }

        if ($request->filled('service_slug')) {
            $serviceSlug = $request->string('service_slug')->toString();
            $serviceCategory = ServiceCategory::query()
                ->where('slug', $serviceSlug)
                ->where('is_active', true)
                ->first();
            $categoryValues = collect([
                $serviceSlug,
                $serviceCategory?->name,
                // Keep existing records created with the previous typo/value format visible.
                $serviceSlug === 'landscapers' ? 'Landscappers' : null,
                $serviceSlug === 'landscapers' ? 'Landscaping' : null,
            ])->filter()->map(fn ($value): string => strtolower(trim((string) $value)))->unique()->values()->all();
            $query->where(function ($organizationQuery) use ($serviceSlug, $categoryValues): void {
                $matchesService = function ($serviceQuery) use ($serviceSlug, $categoryValues): void {
                    $serviceQuery->where('services.slug', $serviceSlug);
                    $serviceQuery->orWhereHas('serviceCategory', fn ($categoryQuery) => $categoryQuery->where('service_categories.slug', $serviceSlug));
                    if ($categoryValues !== []) {
                        $placeholders = implode(', ', array_fill(0, count($categoryValues), '?'));
                        $serviceQuery->orWhereRaw("LOWER(services.category) IN ({$placeholders})", $categoryValues);
                    }
                };
                $organizationQuery
                    ->whereHas('services', $matchesService)
                    ->orWhereHas('ownedServices', $matchesService);
            });
        }

        if ($request->filled('service_group_slug')) {
            $query->whereHas('serviceGroups', fn ($groupQuery) => $groupQuery->where('service_groups.slug', $request->string('service_group_slug')->toString()));
        }

        if ($request->boolean('verified_only')) {
            $query->where('is_verified', true);
        }

        $this->applyExclusiveOrdering($query);
        $this->applyNearbyOrdering($query, $request);

        if ($request->filled('sort')) {
            ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'priority');
        } else {
            $query->orderBy('ranking_priority')->orderByDesc('avg_org_rating');
        }

        $organizations = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            OrganizationResource::collection($organizations),
            $organizations,
            'Organizations retrieved successfully.'
        );
    }

    private function applyNearbyOrdering(\Illuminate\Database\Eloquent\Builder $query, OrganizationIndexRequest $request): void
    {
        if (!$request->filled('latitude') || !$request->filled('longitude')) return;

        $latitude = (float) $request->input('latitude');
        $longitude = (float) $request->input('longitude');
        $distanceSql = '(6371 * acos(least(1, greatest(-1, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))))';
        $query->selectRaw("organizations.*, {$distanceSql} as distance_km", [$latitude, $longitude, $latitude]);

        if ($request->filled('radius')) {
            $query->whereNotNull('latitude')->whereNotNull('longitude')
                ->whereRaw("{$distanceSql} <= ?", [$latitude, $longitude, $latitude, (float) $request->input('radius')]);
        }

        $query->orderBy('distance_km');
    }

    private function applyExclusiveOrdering(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $exclusive = SubscriptionAddon::query()
            ->join('subscriptions', 'subscriptions.id', '=', 'subscription_addons.subscription_id')
            ->join('addons', 'addons.id', '=', 'subscription_addons.addon_id')
            ->whereColumn('subscriptions.organization_id', 'organizations.id')
            ->whereIn('subscriptions.status', ['active', 'trialing'])
            ->where(function ($addonQuery): void {
                $addonQuery->where('addons.feature_key', 'briksy_exclusive')
                    ->orWhere('addons.slug', 'briksy-exclusive');
            })
            ->where(function ($periodQuery): void {
                $periodQuery->whereNull('subscriptions.current_period_start')
                    ->orWhere('subscriptions.current_period_start', '<=', now());
            })
            ->where(function ($periodQuery): void {
                $periodQuery->whereNull('subscriptions.current_period_end')
                    ->orWhere('subscriptions.current_period_end', '>=', now());
            })
            ->selectRaw('1')
            ->limit(1);

        // Keep the organization's selected columns; selectSub replaces them
        // in the current Laravel version and serializes null records.
        $query->addSelect(['has_briksy_exclusive' => $exclusive])->orderByDesc('has_briksy_exclusive');
    }

    public function show(Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        abort_unless($this->publicOrganization($organization), 404);

        $organization->load([
            'organizationType',
            'builderProfile.media',
            'publicAgentProfiles.user',
            'publicAgentProfiles.agentType',
            'publicAgentProfiles.media',
            'publicAgentProfiles' => fn ($profileQuery) => $profileQuery->withCount('properties'),
            'currentSubscription.plan',
            'services.serviceCategory',
            'services.media',
            'ownedServices.serviceCategory',
            'ownedServices.media',
            'serviceGroups',
            'marketingReels',
            'reviews.user',
            'reviews.propertyListing',
        ]);
        $this->recordVisit($organization, request());
        if ($organization->builderProfile) {
            $this->builderAnalytics->record(request(), $organization->id, 'builder_profile_view');
        }

        return $this->success(
            new OrganizationResource($organization),
            'Organization retrieved successfully.'
        );
    }

    public function builderProjects(Request $request, Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        abort_unless($this->publicBuilderOrganization($organization), 404);

        $projects = BuilderProject::query()
            ->where('organization_id', $organization->id)
            ->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)
            ->with(['media', 'marketingReels'])
            ->latest()
            ->get(['id', 'name', 'project_type', 'status', 'description', 'features', 'location', 'state', 'postcode']);

        return $this->success($projects->map(fn (BuilderProject $project): array => [
            'id' => $project->id,
            'name' => $project->name,
            'project_type' => $project->project_type,
            'status' => $project->status,
            'description' => $project->description,
            'features' => $project->features ?? [],
            'location' => $project->location,
            'state' => $project->state,
            'postcode' => $project->postcode,
            'images' => $project->media
                ->where('media_type', 'image')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $request->getSchemeAndHttpHost() . '/api/media/' . $media->id,
                    'is_primary' => (bool) $media->is_primary,
                ])->values()->all(),
            'videos' => $project->media
                ->where('media_type', 'video')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $request->getSchemeAndHttpHost() . '/api/media/' . $media->id,
                ])->values()->all(),
            'shorts' => $project->marketingReels->map(fn ($reel): array => ['id' => $reel->id, 'url' => $request->getSchemeAndHttpHost() . '/api/marketing-reels/' . $reel->id])->values()->all(),
        ])->values()->all(), 'Builder projects retrieved successfully.');
    }

    public function builderProject(Request $request, BuilderProject $builderProject)
    {
        abort_unless($builderProject->status === \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED, 404);

        $builderProject->load(['organization.organizationType', 'organization.builderProfile', 'creator', 'media', 'marketingReels']);
        abort_unless($this->publicBuilderOrganization($builderProject->organization), 404);

        return $this->success([
            'id' => $builderProject->id,
            'name' => $builderProject->name,
            'project_type' => $builderProject->project_type,
            'status' => $builderProject->status,
            'description' => $builderProject->description,
            'features' => $builderProject->features ?? [],
            'location' => $builderProject->location,
            'state' => $builderProject->state,
            'postcode' => $builderProject->postcode,
            'images' => $builderProject->media
                ->where('media_type', 'image')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => request()->getSchemeAndHttpHost() . '/api/media/' . $media->id,
                    'is_primary' => (bool) $media->is_primary,
                ])->values()->all(),
            'videos' => $builderProject->media
                ->where('media_type', 'video')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => request()->getSchemeAndHttpHost() . '/api/media/' . $media->id,
                ])->values()->all(),
            'shorts' => $builderProject->marketingReels->map(fn ($reel): array => ['id' => $reel->id, 'url' => $request->getSchemeAndHttpHost() . '/api/marketing-reels/' . $reel->id])->values()->all(),
            'organization' => $builderProject->organization ? [
                'id' => $builderProject->organization->id,
                'name' => $builderProject->organization->name,
                'slug' => $builderProject->organization->slug,
                'logo_url' => $this->organizationMediaUrl(
                    $request,
                    $builderProject->organization->logo_url,
                    $builderProject->organization->id,
                    'profile',
                    $builderProject->organization->updated_at?->timestamp,
                ),
            ] : null,
            'creator' => $builderProject->creator ? [
                'id' => $builderProject->creator->id,
                'name' => $builderProject->creator->display_name ?: $builderProject->creator->name,
            ] : null,
        ], 'Builder project retrieved successfully.');
    }

    public function homeDesigns(Request $request, Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        abort_unless($this->publicBuilderOrganization($organization), 404);

        $designs = HomeDesign::query()
            ->where('organization_id', $organization->id)
            ->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)
            ->with(['variants', 'facades', 'interiorOptions', 'inclusionPackages', 'media', 'displayHomes', 'houseLandPackages.landPropertyListing'])
            ->latest()
            ->get();

        return $this->success($designs->map(fn (HomeDesign $design): array => $this->publicHomeDesign($request, $design))->values()->all(), 'Home designs retrieved successfully.');
    }

    public function homeDesignSearch(Request $request)
    {
        $query = HomeDesign::query()
            ->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)
            ->with(['organization', 'variants', 'facades', 'interiorOptions', 'inclusionPackages', 'media', 'displayHomes', 'houseLandPackages.landPropertyListing'])
            ->whereHas('organization', fn ($organization) => $this->applyPublicBuilderOrganizationFilter($organization));
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")->orWhere('reference', 'like', "%{$term}%")->orWhere('category', 'like', "%{$term}%"));
        }
        foreach (['bedrooms', 'bathrooms', 'car_spaces', 'storeys'] as $spec) {
            if ($request->filled($spec)) {
                $specExpression = DB::connection()->getDriverName() === 'sqlite'
                    ? "CAST(json_extract(specifications, '$.{$spec}') AS UNSIGNED)"
                    : "CAST(JSON_UNQUOTE(JSON_EXTRACT(specifications, '$.{$spec}')) AS UNSIGNED)";
                $query->whereRaw($specExpression . ' >= ?', [(int) $request->input($spec)]);
            }
        }
        if ($request->filled('builder_id')) $query->where('organization_id', $request->string('builder_id')->toString());
        $jsonNumber = fn (string $column, string $path): string => DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(json_extract({$column}, '$.{$path}') AS DECIMAL(12,2))"
            : "CAST(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$path}')) AS DECIMAL(12,2))";
        if ($request->filled('min_price')) $query->whereRaw($jsonNumber('pricing', 'starting_price') . ' >= ?', [(float) $request->input('min_price')]);
        if ($request->filled('max_price')) $query->whereRaw($jsonNumber('pricing', 'starting_price') . ' <= ?', [(float) $request->input('max_price')]);
        if ($request->filled('min_area_sqm')) $query->whereRaw($jsonNumber('specifications', 'total_floor_area_sqm') . ' >= ?', [(float) $request->input('min_area_sqm')]);
        if ($request->filled('max_area_sqm')) $query->whereRaw($jsonNumber('specifications', 'total_floor_area_sqm') . ' <= ?', [(float) $request->input('max_area_sqm')]);
        if ($request->filled('category')) $query->where('category', $request->string('category')->toString());
        if ($request->filled('collection')) $query->where('collection', $request->string('collection')->toString());
        if ($request->filled('service_area')) $query->whereJsonContains('service_areas', $request->string('service_area')->toString());
        if ($request->filled('state')) $query->whereJsonContains('service_areas', $request->string('state')->toString());
        foreach (['min_lot_area_sqm' => 'minimum_lot_area_sqm'] as $requestKey => $specKey) {
            if ($request->filled($requestKey)) {
                $query->whereRaw($jsonNumber('specifications', $specKey) . ' >= ?', [(float) $request->input($requestKey)]);
            }
        }
        foreach (['min_lot_width' => 'width_m', 'min_lot_depth' => 'depth_m'] as $requestKey => $lotKey) {
            if ($request->filled($requestKey)) {
                $minimum = (float) $request->input($requestKey);
                $query->where(function ($designQuery) use ($jsonNumber, $lotKey, $minimum): void {
                    $designQuery
                        ->where(function ($specQuery) use ($jsonNumber, $lotKey, $minimum): void {
                            $legacyKey = $lotKey === 'width_m' ? 'minimum_lot_width' : 'minimum_lot_depth';
                            $specQuery->whereRaw($jsonNumber('specifications', "minimum_lot_requirements.{$lotKey}") . ' >= ?', [$minimum])
                                ->orWhereRaw($jsonNumber('specifications', $legacyKey) . ' >= ?', [$minimum]);
                        })
                        ->orWhereHas('variants', function ($variantQuery) use ($jsonNumber, $lotKey, $minimum): void {
                            $variantQuery->whereRaw($jsonNumber('minimum_lot_requirements', $lotKey) . ' >= ?', [$minimum]);
                        });
                });
            }
        }
        if ($request->filled('architectural_style')) {
            $style = $request->string('architectural_style')->toString();
            $query->whereHas('facades', fn ($facade) => $facade->where('status', 'active')->where('architectural_style', $style));
        }
        if ($request->boolean('has_customisations')) $query->where(fn ($builder) => $builder->whereHas('interiorOptions', fn ($options) => $options->where('status', 'active'))->orWhereHas('facades', fn ($facades) => $facades->where('status', 'active')));
        if ($request->boolean('has_display_homes')) $query->whereHas('organization.displayHomes', fn ($displayHome) => $displayHome->where('status', 'published')->where(fn ($nested) => $nested->whereNull('home_design_id')->orWhereColumn('home_design_id', 'home_designs.id')));
        if ($request->boolean('has_house_land_packages')) {
            $query->whereHas('organization.houseLandPackages', function ($package) {
                $package->where('status', 'published')
                    ->whereIn('availability_status', ['available', 'reserved'])
                    ->where(fn ($nested) => $nested->whereNull('home_design_id')->orWhereColumn('home_design_id', 'home_designs.id'));
                $this->whereLandListingAvailable($package);
            });
        }
        match ($request->string('sort')->toString()) {
            'price_asc' => $query->orderByRaw($jsonNumber('pricing', 'starting_price') . ' ASC'),
            'price_desc' => $query->orderByRaw($jsonNumber('pricing', 'starting_price') . ' DESC'),
            'most_viewed' => $query->orderByDesc(BuilderAnalyticsEvent::query()->selectRaw('count(*)')->whereColumn('home_design_id', 'home_designs.id')->where('event_type', 'home_design_view')),
            'most_saved' => $query->orderByDesc(Favorite::query()->selectRaw('count(*)')->where('favoritable_type', HomeDesign::class)->whereColumn('favoritable_id', 'home_designs.id')),
            'oldest' => $query->oldest(),
            default => $query->latest(),
        };
        $designs = $query->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated(collect($designs->items())->map(fn (HomeDesign $design): array => $this->publicHomeDesign($request, $design)), $designs, 'Home designs retrieved successfully.');
    }

    public function homeDesign(Request $request, string $homeDesign)
    {
        $homeDesign = HomeDesign::query()
            ->where(fn ($query) => $query->whereKey($homeDesign)->orWhere('slug', $homeDesign))
            ->with(['organization.organizationType', 'organization.builderProfile'])
            ->firstOrFail();
        abort_unless($homeDesign->status === \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED, 404);
        abort_unless($this->publicBuilderOrganization($homeDesign->organization), 404);
        $this->builderAnalytics->record($request, $homeDesign->organization_id, 'home_design_view', ['home_design_id' => $homeDesign->id]);
        return $this->success($this->publicHomeDesign($request, $homeDesign->load(['organization', 'variants', 'facades', 'interiorOptions', 'inclusionPackages', 'media', 'displayHomes', 'houseLandPackages.landPropertyListing'])), 'Home design retrieved successfully.');
    }

    public function landCompatibility(Request $request, HomeDesign $homeDesign)
    {
        abort_unless($homeDesign->status === PropertyWorkflow::STATUS_PUBLISHED, 404);
        $homeDesign->loadMissing(['organization.organizationType', 'organization.builderProfile']);
        abort_unless($this->publicBuilderOrganization($homeDesign->organization), 404);
        $data = $request->validate([
            'variant_id' => ['nullable', 'uuid', 'exists:home_design_variants,id'],
            'lot_width' => ['nullable', 'numeric', 'min:0'],
            'lot_depth' => ['nullable', 'numeric', 'min:0'],
            'lot_area_sqm' => ['nullable', 'numeric', 'min:0'],
        ]);

        $variant = null;
        if (!empty($data['variant_id'])) {
            $variant = $homeDesign->variants()->whereKey($data['variant_id'])->where('status', 'active')->first();
            abort_unless($variant, 422, 'The selected design variant is not valid.');
        }

        $specifications = $homeDesign->specifications ?? [];
        $requirements = $variant?->minimum_lot_requirements
            ?: ($specifications['minimum_lot_requirements'] ?? []);
        $requirements = is_array($requirements) ? $requirements : [];
        $requirements = [
            'lot_width' => $requirements['lot_width'] ?? $requirements['minimum_lot_width'] ?? $specifications['minimum_lot_width'] ?? null,
            'lot_depth' => $requirements['lot_depth'] ?? $requirements['minimum_lot_depth'] ?? $specifications['minimum_lot_depth'] ?? null,
            'lot_area_sqm' => $requirements['lot_area_sqm'] ?? $requirements['minimum_lot_area_sqm'] ?? $specifications['minimum_lot_area_sqm'] ?? null,
        ];
        $provided = [
            'lot_width' => $data['lot_width'] ?? null,
            'lot_depth' => $data['lot_depth'] ?? null,
            'lot_area_sqm' => $data['lot_area_sqm'] ?? null,
        ];
        $comparisons = [];
        $failed = false;
        $missing = false;
        foreach ($requirements as $key => $minimum) {
            if ($minimum === null || $minimum === '') continue;
            if ($provided[$key] === null) {
                $missing = true;
                continue;
            }
            $comparisons[$key] = ['provided' => (float) $provided[$key], 'minimum' => (float) $minimum, 'passes' => (float) $provided[$key] >= (float) $minimum];
            if (!$comparisons[$key]['passes']) $failed = true;
        }
        $status = $failed ? 'potentially_incompatible' : ($missing || !$requirements ? 'insufficient_information' : 'potentially_compatible');

        return $this->success([
            'status' => $status,
            'requirements' => $requirements,
            'provided' => $provided,
            'comparisons' => $comparisons,
            'disclaimer' => 'This is a preliminary compatibility check only. Final suitability depends on planning rules, setbacks, easements, covenants, orientation, soil, slope, council requirements and builder assessment.',
        ], 'Preliminary land compatibility calculated successfully.');
    }

    public function displayHomes(Request $request, Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        abort_unless($this->publicBuilderOrganization($organization), 404);

        $items = BuilderDisplayHome::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)))
            ->with(['homeDesign', 'variant', 'media'])
            ->latest()
            ->get();
        return $this->success($items->map(fn ($item): array => array_merge($item->toArray(), ['media' => $this->publicCatalogueMedia($request, $item->media)]))->values()->all(), 'Display homes retrieved successfully.');
    }

    public function displayHomeSearch(Request $request)
    {
        $query = BuilderDisplayHome::query()
            ->where('status', 'published')
            ->where('is_temporarily_closed', false)
            ->whereHas('organization', fn ($organization) => $this->applyPublicBuilderOrganizationFilter($organization))
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', PropertyWorkflow::STATUS_PUBLISHED)))
            ->with(['organization', 'homeDesign', 'variant', 'media']);
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")->orWhere('suburb', 'like', "%{$term}%")->orWhere('state', 'like', "%{$term}%"));
        }
        if ($request->filled('state')) $query->where('state', $request->string('state')->toString());
        $items = $query->latest()->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated(collect($items->items())->map(fn ($item): array => array_merge($item->toArray(), ['media' => $this->publicCatalogueMedia($request, $item->media)])), $items, 'Display homes retrieved successfully.');
    }

    public function displayHome(Request $request, string $displayHome)
    {
        $displayHome = BuilderDisplayHome::query()->where(fn ($query) => $query->whereKey($displayHome)->orWhere('slug', $displayHome))->firstOrFail();
        abort_unless($displayHome->status === 'published', 404);
        $displayHome->load(['organization.organizationType', 'organization.builderProfile', 'homeDesign', 'variant', 'media']);
        abort_unless($this->publicBuilderOrganization($displayHome->organization), 404);
        abort_unless(!$displayHome->homeDesign || $displayHome->homeDesign->status === PropertyWorkflow::STATUS_PUBLISHED, 404);
        $this->builderAnalytics->record($request, $displayHome->organization_id, 'display_home_view', ['display_home_id' => $displayHome->id, 'home_design_id' => $displayHome->home_design_id]);

        return $this->success(array_merge($displayHome->toArray(), ['media' => $this->publicCatalogueMedia($request, $displayHome->media)]), 'Display home retrieved successfully.');
    }

    public function houseLandPackages(Request $request, Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        abort_unless($this->publicBuilderOrganization($organization), 404);

        $items = BuilderHouseLandPackage::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'published')
            ->where(fn ($query) => $this->whereLandListingAvailable($query))
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)))
            ->with(['homeDesign', 'variant', 'landPropertyListing', 'media'])
            ->latest()
            ->get();
        return $this->success($items->map(fn ($item): array => $this->publicHouseLandPackage($request, $item))->values()->all(), 'House and land packages retrieved successfully.');
    }

    public function houseLandPackageSearch(Request $request)
    {
        $query = BuilderHouseLandPackage::query()
            ->where('status', 'published')
            ->whereIn('availability_status', ['available', 'reserved'])
            ->where(fn ($query) => $this->whereLandListingAvailable($query))
            ->whereHas('organization', fn ($organization) => $this->applyPublicBuilderOrganizationFilter($organization))
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', PropertyWorkflow::STATUS_PUBLISHED)))
            ->with(['organization', 'homeDesign', 'variant', 'landPropertyListing', 'media']);
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$term}%")->orWhere('estate_name', 'like', "%{$term}%")->orWhere('suburb', 'like', "%{$term}%")->orWhere('state', 'like', "%{$term}%"));
        }
        if ($request->filled('state')) $query->where('state', $request->string('state')->toString());
        if ($request->filled('min_price') || $request->filled('max_price')) $query->where('pricing_status', '!=', 'contact_builder');
        if ($request->filled('min_price')) $query->where('total_price', '>=', (float) $request->input('min_price'));
        if ($request->filled('max_price')) $query->where('total_price', '<=', (float) $request->input('max_price'));
        $items = $query->latest()->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated(collect($items->items())->map(fn ($item): array => $this->publicHouseLandPackage($request, $item)), $items, 'House and land packages retrieved successfully.');
    }

    public function houseLandPackage(Request $request, string $houseLandPackage)
    {
        $houseLandPackage = BuilderHouseLandPackage::query()->where(fn ($query) => $query->whereKey($houseLandPackage)->orWhere('slug', $houseLandPackage))->firstOrFail();
        abort_unless($houseLandPackage->status === 'published', 404);
        $houseLandPackage->load(['organization.organizationType', 'organization.builderProfile', 'homeDesign', 'variant', 'landPropertyListing', 'media']);
        abort_unless($this->publicBuilderOrganization($houseLandPackage->organization), 404);
        abort_unless(!$houseLandPackage->homeDesign || $houseLandPackage->homeDesign->status === PropertyWorkflow::STATUS_PUBLISHED, 404);
        abort_unless($this->landListingAvailable($houseLandPackage->landPropertyListing), 404);
        $this->builderAnalytics->record($request, $houseLandPackage->organization_id, 'house_land_package_view', ['house_land_package_id' => $houseLandPackage->id, 'home_design_id' => $houseLandPackage->home_design_id]);

        return $this->success($this->publicHouseLandPackage($request, $houseLandPackage), 'House and land package retrieved successfully.');
    }

    private function publicHomeDesign(Request $request, HomeDesign $design): array
    {
        return [
            'id' => $design->id,
            'organization_id' => $design->organization_id,
            'name' => $design->name,
            'reference' => $design->reference,
            'slug' => $design->slug,
            'category' => $design->category,
            'collection' => $design->collection,
            'short_description' => $design->short_description,
            'description' => $design->description,
            'is_featured' => (bool) $design->is_featured,
            'specifications' => $design->specifications ?? [],
            'features' => $design->features ?? [],
            'construction_information' => $design->construction_information ?? [],
            'pricing' => $design->pricing ?? [],
            'service_areas' => $design->service_areas ?? [],
            'variants' => $design->relationLoaded('variants') ? $design->variants->values()->all() : [],
            'facades' => $design->relationLoaded('facades') ? $design->facades->values()->all() : [],
            'interior_options' => $design->relationLoaded('interiorOptions') ? $design->interiorOptions->values()->all() : [],
            'inclusion_packages' => $design->relationLoaded('inclusionPackages') ? $design->inclusionPackages->values()->all() : [],
            'media' => $design->relationLoaded('media') ? $design->media->map(fn ($media): array => [
                'id' => $media->id,
                'type' => $media->media_type,
                'document_category' => $media->document_category,
                'url' => rtrim($request->getSchemeAndHttpHost(), '/') . '/api/media/' . $media->id,
                'is_primary' => (bool) $media->is_primary,
                'sort_order' => (int) $media->sort_order,
            ])->values()->all() : [],
            'documents' => $design->relationLoaded('media') ? $design->media->where('media_type', 'document')->map(fn ($media): array => [
                'id' => $media->id,
                'url' => rtrim($request->getSchemeAndHttpHost(), '/') . '/api/media/' . $media->id,
                'name' => basename((string) $media->file_url),
                'category' => $media->document_category ?? 'general',
            ])->values()->all() : [],
            'display_homes' => $design->relationLoaded('displayHomes') ? $design->displayHomes->where('status', 'published')->map(fn (BuilderDisplayHome $item): array => ['id' => $item->id, 'slug' => $item->slug, 'name' => $item->name, 'address' => $item->address, 'suburb' => $item->suburb, 'state' => $item->state, 'postcode' => $item->postcode])->values()->all() : [],
            'house_land_packages' => $design->relationLoaded('houseLandPackages') ? $design->houseLandPackages->filter(fn (BuilderHouseLandPackage $item): bool => $item->status === 'published' && in_array($item->availability_status, ['available', 'reserved'], true) && $this->landListingAvailable($item->landPropertyListing))->map(fn (BuilderHouseLandPackage $item): array => ['id' => $item->id, 'name' => $item->name, 'slug' => $item->slug, 'total_price' => $item->pricing_status === 'contact_builder' ? null : $item->total_price, 'pricing_status' => $item->pricing_status, 'suburb' => $item->suburb, 'state' => $item->state, 'postcode' => $item->postcode])->values()->all() : [],
            'organization' => $design->relationLoaded('organization') && $design->organization ? [
                'id' => $design->organization->id,
                'name' => $design->organization->name,
                'slug' => $design->organization->slug,
                'logo_url' => $design->organization->logo_url,
            ] : null,
        ];
    }

    private function applyPublicBuilderOrganizationFilter($query): void
    {
        $query
            ->whereHas('organizationType', fn ($type) => $type->where('is_active', true)->where('capability_profile', 'builder'))
            // Existing catalogue records may predate BuilderProfile. Keep those
            // public, but require an explicit profile to be published when one exists.
            ->where(function ($builder): void {
                $builder
                    ->whereDoesntHave('builderProfile')
                    ->orWhereHas('builderProfile', fn ($profile) => $profile->where('is_published', true))
                    // A builder with an approved/published property is still
                    // discoverable even if its optional builder profile has
                    // not been completed or published yet.
                    ->orWhereHas('propertyListings', fn ($property) => $property->visibleToSeekers());
            });
    }

    private function publicBuilderOrganization(?Organization $organization): bool
    {
        if (!$organization
            || !($organization->organizationType?->is_active ?? false)
            || $organization->organizationType?->capability_profile !== 'builder') {
            return false;
        }

        return !$organization->builderProfile
            || (bool) $organization->builderProfile->is_published
            || $organization->propertyListings()->visibleToSeekers()->exists();
    }

    private function publicOrganization(?Organization $organization): bool
    {
        if (!$organization || !($organization->organizationType?->is_active ?? false)) {
            return false;
        }

        if ($organization->organizationType->capability_profile === 'builder') {
            return !$organization->builderProfile
                || (bool) $organization->builderProfile->is_published
                || $organization->propertyListings()->visibleToSeekers()->exists();
        }

        return true;
    }

    private function publicCatalogueMedia(Request $request, $media): array
    {
        return collect($media)->map(fn ($item): array => [
            'id' => $item->id,
            'type' => $item->media_type,
            'document_category' => $item->document_category,
            'url' => rtrim($request->getSchemeAndHttpHost(), '/') . '/api/media/' . $item->id,
            'is_primary' => (bool) $item->is_primary,
            'sort_order' => (int) $item->sort_order,
        ])->values()->all();
    }

    private function publicHouseLandPackage(Request $request, BuilderHouseLandPackage $package): array
    {
        $data = $package->toArray();
        $landListing = $package->landPropertyListing;
        if ($package->pricing_status === 'contact_builder') {
            // The builder keeps the saved prices but chose not to publish them.
            $data = array_merge($data, ['land_price' => null, 'house_price' => null, 'total_price' => null, 'estimated_additional_costs' => null]);
        }

        return array_merge($data, [
            'media' => $this->publicCatalogueMedia($request, $package->media),
            'land_listing' => $landListing ? [
                'id' => $landListing->id,
                'title' => $landListing->title,
                'status' => $landListing->status,
                'transaction_status' => $landListing->transaction_status,
                'address' => $landListing->formatted_address ?: $landListing->full_address ?: $landListing->address,
                'suburb' => $landListing->suburb,
                'state' => $landListing->state,
                'postcode' => $landListing->postcode,
                'land_area_sqm' => $landListing->land_area_sqm,
            ] : null,
        ]);
    }

    private function whereLandListingAvailable($query): void
    {
        $query->where(function ($landQuery): void {
            $landQuery
                ->whereNull('land_property_listing_id')
                ->orWhereHas('landPropertyListing', fn ($listing) => $listing
                    ->where('status', PropertyWorkflow::STATUS_PUBLISHED)
                    ->where(function ($transaction) {
                        $transaction->whereNull('transaction_status')->orWhereNotIn('transaction_status', ['sold', 'leased', 'withdrawn', 'unavailable']);
                    }));
        });
    }

    private function landListingAvailable(?\App\Models\PropertyListing $listing): bool
    {
        return !$listing
            || ($listing->status === PropertyWorkflow::STATUS_PUBLISHED
                && !in_array((string) $listing->transaction_status, ['sold', 'leased', 'withdrawn', 'unavailable'], true));
    }

    private function organizationMediaUrl(
        Request $request,
        ?string $url,
        string $organizationId,
        string $type,
        ?int $version = null,
    ): ?string {
        if (!$url) {
            return null;
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return rtrim($request->getSchemeAndHttpHost(), '/') . $url;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/')
            . "/api/organization-media/{$organizationId}/{$type}?v="
            . rawurlencode((string) ($version ?? time()));
    }

    private function recordVisit(Organization $organization, Request $request): void
    {
        if (!Schema::hasTable('visitor_logs')) {
            return;
        }

        VisitorLog::query()->create([
            'viewer_id' => $request->user()?->id,
            'organization_id' => $organization->id,
            'property_listing_id' => null,
            'ip_address' => $request->ip(),
        ]);
    }
}
