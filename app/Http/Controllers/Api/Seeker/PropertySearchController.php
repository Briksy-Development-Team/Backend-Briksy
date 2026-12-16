<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Seeker\PropertyListingIndexRequest;
use App\Http\Resources\Seeker\PropertyListingResource;
use App\Models\PropertyListing;
use App\Models\SubscriptionAddon;
use App\Models\VisitorLog;
use App\Services\PropertyAnalyticsService;
use App\Services\GooglePlacesService;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PropertySearchController extends Controller
{
    public function __construct(private readonly PropertyAnalyticsService $analytics, private readonly GooglePlacesService $googlePlaces) {}

    public function nearbyPlaces(PropertyListing $propertyListing)
    {
        abort_unless(PropertyListing::query()->visibleToSeekers()->whereKey($propertyListing->getKey())->exists(), 404);

        try {
            return $this->success($this->googlePlaces->nearbyForProperty($propertyListing), 'Nearby places retrieved successfully.');
        } catch (\Throwable $exception) {
            report($exception);

            return $this->success([], 'Nearby places are temporarily unavailable.');
        }
    }

    public function adminNearbyPlaces(Request $request, PropertyListing $propertyListing)
    {
        $user = $request->user();
        abort_unless(
            $user && ($user->isSuperAdmin() || $user->isGlobalStaff() || $user->organization_id === $propertyListing->org_id),
            403
        );

        try {
            return $this->success($this->googlePlaces->nearbyForProperty($propertyListing), 'Nearby places retrieved successfully.');
        } catch (\Throwable $exception) {
            report($exception);

            return $this->success([], 'Nearby places are temporarily unavailable.');
        }
    }

    public function index(PropertyListingIndexRequest $request)
    {
        $query = PropertyListing::query()
            ->visibleToSeekers()
            ->with(['organization.organizationType', 'organization.currentSubscription.plan', 'organization.currentSubscription.addons.addon', 'creator', 'propertyType', 'media', 'agentProfiles.user', 'agentProfiles.organization', 'agentProfiles.media', 'marketingReels', 'features.group', 'offers' => fn ($offerQuery) => $offerQuery->where('is_active', true)->orderBy('sort_order')]);

        if ($viewerId = $request->user('sanctum')?->id) {
            $query->withExists(['favorites as is_favourite' => fn ($favoriteQuery) => $favoriteQuery->where('user_id', $viewerId)]);
        }

        // Search terms from the public website are also used by region/state
        // breadcrumbs (for example, `q=WA`). Include the listing state so
        // those links return the matching properties instead of an empty set.
        ApiQueryBuilder::applySearch($query, $request->search(), ['title', 'description', 'suburb', 'state', 'postcode']);
        ApiQueryBuilder::applyExactFilters($query, [
            'suburb' => $request->input('suburb'),
            'postcode' => $request->input('postcode'),
        ]);

        if ($request->boolean('auction_only')) {
            // Keep auction listings discoverable after the auction date so
            // the listing/detail page can show auction history and details.
            // Upcoming-only filtering can be added separately when needed.
            $query->where('is_auction', true);
        }

        $purpose = strtoupper((string) $request->input('purpose'));
        if (in_array($purpose, ['SELL', 'RENT'], true)) {
            // Rent must not include sale-only or dual-purpose records in the
            // rent tab. Buy remains compatible with BOTH listings because
            // those listings are explicitly available for sale as well.
            $query->whereIn('listing_purpose', $purpose === 'RENT' ? ['RENT'] : ['SELL', 'BOTH']);
        } elseif ($purpose === 'BOTH') {
            $query->where('listing_purpose', 'BOTH');
        }

        if ($request->filled('category')) {
            $query->whereHas('propertyType', fn ($typeQuery) => $typeQuery->where('category', $request->string('category')->toString()));
        }
        if ($request->filled('transaction_status')) {
            $query->where('transaction_status', strtoupper($request->string('transaction_status')->toString()));
        }
        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->input('min_price'));
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->input('max_price'));
        }
        if ($request->boolean('has_price')) {
            $query->whereNotNull('price');
        }
        if ($request->filled('property_types')) {
            $propertyTypeSlugs = collect($request->input('property_types', []))
                ->map(fn (string $slug): string => match ($slug) {
                    'apartment' => 'apartment-unit',
                    default => $slug,
                })
                ->values()
                ->all();
            $query->whereHas('propertyType', fn ($typeQuery) => $typeQuery->whereIn('slug', $propertyTypeSlugs));
        }

        $this->applyPropertyAttributeFilters($query, $request);
        $this->applyExclusiveOrdering($query);
        $this->applyNearbyOrdering($query, $request);

        if ($request->filled('organization_slug')) {
            $query->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('slug', $request->string('organization_slug')->toString()));
        }

        if ($request->filled('organization_id')) {
            $query->where('org_id', $request->string('organization_id')->toString());
        }

        if ($request->filled('agent_profile_id')) {
            $query->whereHas('agentProfiles', fn ($agentQuery) => $agentQuery->whereKey($request->string('agent_profile_id')->toString()));
        }

        if ($request->filled('organization_type')) {
            $query->whereHas('organization.organizationType', fn ($typeQuery) => $typeQuery->where('slug', $request->string('organization_type')->toString()));
        }

        if ($request->filled('service_slug')) {
            $query->whereHas('organization.services', fn ($serviceQuery) => $serviceQuery->where('services.slug', $request->string('service_slug')->toString()));
        }

        if ($request->boolean('verified_only')) {
            $query->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('is_verified', true));
        }

        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at');

        $properties = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            PropertyListingResource::collection($properties),
            $properties,
            'Property listings retrieved successfully.'
        );
    }

    private function applyNearbyOrdering(\Illuminate\Database\Eloquent\Builder $query, PropertyListingIndexRequest $request): void
    {
        if (!$request->filled('latitude') || !$request->filled('longitude')) return;

        $latitude = (float) $request->input('latitude');
        $longitude = (float) $request->input('longitude');
        $distanceSql = '(6371 * acos(least(1, greatest(-1, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))))';
        $query->selectRaw("property_listings.*, {$distanceSql} as distance_km", [$latitude, $longitude, $latitude]);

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
            ->whereColumn('subscriptions.organization_id', 'property_listings.org_id')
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

        // selectSub replaces the model's selected columns in the current
        // Laravel version, which makes every resource attribute null. Append
        // the computed flag instead so the listing columns are preserved.
        $query->addSelect(['has_briksy_exclusive' => $exclusive])->orderByDesc('has_briksy_exclusive');
    }

    public function show(PropertyListing $propertyListing)
    {
        $query = PropertyListing::query()
            ->visibleToSeekers()
            ->with(['organization.organizationType', 'organization.currentSubscription.plan', 'organization.currentSubscription.addons.addon', 'creator', 'propertyType', 'media', 'agentProfiles.user', 'agentProfiles.organization', 'agentProfiles.media', 'marketingReels', 'features.group', 'offers' => fn ($offerQuery) => $offerQuery->where('is_active', true)->orderBy('sort_order')]);

        if ($viewerId = request()->user('sanctum')?->id) {
            $query->withExists(['favorites as is_favourite' => fn ($favoriteQuery) => $favoriteQuery->where('user_id', $viewerId)]);
        }

        $property = $query->findOrFail($propertyListing->id);

        $this->recordVisit($property, request());
        $this->analytics->record($property, request(), 'property_view');

        return $this->success(
            new PropertyListingResource($property),
            'Property listing retrieved successfully.'
        );
    }

    private function applyPropertyAttributeFilters(\Illuminate\Database\Eloquent\Builder $query, PropertyListingIndexRequest $request): void
    {
        $minimums = [
            'bedrooms' => ['studio', '1', '2', '3', '4', '5_plus'],
            'bathrooms' => ['1', '2', '3_plus'],
            'car_spaces' => ['1', '2', '3_plus'],
        ];

        foreach ($minimums as $input => $options) {
            if (! $request->filled($input) || (int) $request->input($input) < 1) {
                continue;
            }

            $minimum = (int) $request->input($input);
            $column = $input === 'bedrooms' ? 'bedroom_option' : ($input === 'bathrooms' ? 'bathroom_option' : 'car_space_option');
            $query->whereIn($column, array_values(array_filter($options, function (string $option) use ($minimum): bool {
                $value = $option === 'studio' ? 0 : ($option === '5_plus' || $option === '3_plus' ? 5 : (int) $option);
                return $value >= $minimum;
            })));
        }

        if ($request->filled('min_land_size')) {
            $query->where('land_area_sqm', '>=', $request->input('min_land_size'));
        }
        if ($request->filled('max_land_size')) {
            $query->where('land_area_sqm', '<=', $request->input('max_land_size'));
        }

        foreach ($request->input('features', []) as $featureSlug) {
            $query->whereHas('features', fn ($featureQuery) => $featureQuery->where('property_features.slug', $featureSlug));
        }
    }

    private function recordVisit(PropertyListing $property, \Illuminate\Http\Request $request): void
    {
        if (!Schema::hasTable('visitor_logs')) {
            return;
        }

        VisitorLog::query()->create([
            'viewer_id' => $request->user()?->id,
            'organization_id' => $property->org_id,
            'property_listing_id' => $property->id,
            'ip_address' => $request->ip(),
        ]);
    }
}
