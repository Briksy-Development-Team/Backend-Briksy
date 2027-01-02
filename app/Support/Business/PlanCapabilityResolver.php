<?php

namespace App\Support\Business;

use App\Models\SubscriptionPlan;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Organization;
use App\Models\User;
use App\Models\SubscriptionAddon;
use App\Models\PropertyOffer;
use App\Models\ServiceOffer;
use Illuminate\Support\Collection;

final class PlanCapabilityResolver
{
    /**
     * The plan JSON remains the source of truth, while these stable keys keep
     * controllers and clients independent of presentation labels.
     */
    private const FEATURE_ALIASES = [
        'verified_badge' => ['Verified Badge'],
        // Builder plans call this capability "Custom Branding" while other
        // plans call it "Business Profile". Both include the organization
        // profile picture and banner uploads.
        'business_profile' => ['Business Profile', 'Custom Branding'],
        'buyer_profile' => ['Business Profile', 'Professional Agency Profile'],
        'service_management' => ['Business Profile', 'Service Management'],
        'service_enquiry' => ['Lead History', 'Service Enquiry', 'Buyer Enquiry Forms'],
        'service_areas' => ['Service Areas'],
        'service_categories' => ['Service Categories'],
        'active_services' => ['Active Services', 'Services'],
        'property_listings' => ['Property Listings', 'Properties'],
        'staff_members' => ['Team Members', 'Staff Seats'],
        'maximum_images' => ['Images', 'Portfolio Photos', 'Service Images', 'Property Images', 'Project Images', 'Home Design Images', 'Images Limit'],
        'maximum_videos' => ['Videos', 'Portfolio Videos', 'Service Videos', 'Property Videos', 'Project Videos', 'Home Design Videos', 'Videos Limit'],
        'video_upload' => ['Videos', 'Portfolio Videos', 'Video Upload', 'Project Videos', 'Home Design Videos', 'Videos Limit'],
        'reels' => ['Reels'],
        'projects' => ['Projects'],
        'project_listings' => ['Project Listings'],
        'home_designs' => ['Home Designs'],
        'design_variants' => ['Design Variants', 'Home Design Variants', 'Variants'],
        'display_homes' => ['Display Homes', 'Projects', 'Project Listings'],
        'house_land_packages' => ['House & Land Packages', 'Projects', 'Project Listings'],
        'buyer_briefs' => ['Buyer Briefs'],
        'promo_offers' => ['Promo Offers'],
        'analytics' => ['Analytics Dashboard', 'Performance Analytics'],
    ];
    public function category(User $user): ?string
    {
        return match ($user->organization?->organizationType?->slug) {
            'property-management' => 'real-estate',
            'solo-traders' => 'trades-professionals',
            default => $user->organization?->organizationType?->slug,
        };
    }

    public function isAgent(User $user): bool
    {
        return (bool) $user->organization?->organizationType?->isAgentType();
    }

    public function planFamily(User $user): ?string
    {
        $configuredFamily = $user->organization?->organizationType?->plan_family;
        if ($configuredFamily) {
            return $configuredFamily;
        }

        return match ($this->category($user)) {
            'real-estate' => 'property_owner',
            'buyers-agent', 'real-estate-agent' => 'buyers_agent',
            'builders' => 'builders',
            'trades-professionals' => 'trades_professional',
            default => null,
        };
    }

    public function plan(User $user): ?SubscriptionPlan
    {
        $organizationPlan = $user->organization?->plan;
        if ($organizationPlan) {
            return $organizationPlan;
        }

        // Trial accounts created before checkout do not have plan_id yet. Use
        // the entry plan for the resolved business family so entitlements and
        // usage reflect the plan the account is actually trialling.
        $family = $this->planFamily($user);
        if (!$family) {
            return null;
        }

        return SubscriptionPlan::query()
            ->where('plan_family', $family)
            ->visibleTo()
            ->orderByRaw('COALESCE(monthly_price, price, 0) asc')
            ->first();
    }

    /**
     * Resolve public plan entitlement without requiring an authenticated user.
     * Verification remains a separate organization concern.
     */
    public function organizationFeatureEnabled(Organization $organization, string $key): bool
    {
        $subscription = $organization->relationLoaded('currentSubscription')
            ? $organization->getRelation('currentSubscription')
            : $organization->currentSubscription()->with('plan')->first();

        if (!$subscription || !in_array($subscription->status, ['active', 'trialing'], true)) {
            return false;
        }

        if (($subscription->current_period_start?->isFuture() ?? false)
            || ($subscription->current_period_end?->isPast() ?? false)) {
            return false;
        }

        $aliases = self::FEATURE_ALIASES[$key] ?? [$key];
        return collect($subscription->plan?->features ?? [])->contains(
            fn (array $feature): bool => collect($aliases)->contains(
                fn (string $alias): bool => strcasecmp((string) ($feature['name'] ?? ''), $alias) === 0
            ) && (bool) ($feature['enabled'] ?? false)
        );
    }

    public function organizationAddonFeatureEnabled(Organization $organization, string $featureKey): bool
    {
        $subscription = $organization->relationLoaded('currentSubscription')
            ? $organization->getRelation('currentSubscription')
            : $organization->currentSubscription()->with('addons.addon')->first();

        if (!$subscription || !in_array($subscription->status, ['active', 'trialing'], true)) {
            return false;
        }

        if (($subscription->current_period_start?->isFuture() ?? false)
            || ($subscription->current_period_end?->isPast() ?? false)) {
            return false;
        }

        $normalizedFeatureKey = strtolower(trim($featureKey));
        $normalizedSlug = str_replace('_', '-', $normalizedFeatureKey);

        return $subscription->addons
            ->loadMissing('addon')
            ->filter(fn (SubscriptionAddon $subscriptionAddon): bool => $subscriptionAddon->isCurrentlyActive())
            ->contains(function (SubscriptionAddon $subscriptionAddon) use ($normalizedFeatureKey, $normalizedSlug): bool {
                $addon = $subscriptionAddon->addon;
                if (!$addon) {
                    return false;
                }

                return in_array(strtolower(trim((string) $addon->feature_key)), [$normalizedFeatureKey, $normalizedSlug], true)
                    || in_array(strtolower(trim((string) $addon->slug)), [$normalizedFeatureKey, $normalizedSlug], true);
            });
    }

    public function feature(User $user, string $name): array
    {
        $plan = $this->plan($user);
        $feature = collect($plan?->features ?? [])->first(fn (array $item): bool => strcasecmp((string) ($item['name'] ?? ''), $name) === 0);

        return [
            'name' => $name,
            'enabled' => (bool) ($feature['enabled'] ?? false),
            'value' => array_key_exists('value', $feature ?? []) ? $feature['value'] : null,
        ];
    }

    public function featureByKey(User $user, string $key): array
    {
        $aliases = self::FEATURE_ALIASES[$key] ?? [$key];
        foreach ($aliases as $alias) {
            $feature = $this->feature($user, $alias);
            if ($feature['enabled'] || $feature['value'] !== null) {
                return ['key' => $key, 'configured' => true] + $feature;
            }

            if ($user->organization?->plan && collect($user->organization->plan->features ?? [])
                ->contains(fn (array $item): bool => strcasecmp((string) ($item['name'] ?? ''), $alias) === 0)) {
                return ['key' => $key, 'configured' => true] + $feature;
            }
        }

        $normalizedKey = strtolower(trim($key));
        $addon = $user->organization?->currentSubscription?->addons?->first(function ($subscriptionAddon) use ($normalizedKey): bool {
            if (!$subscriptionAddon->isCurrentlyActive()) {
                return false;
            }
            $addon = $subscriptionAddon->addon;
            if (!$addon) {
                return false;
            }

            return in_array($normalizedKey, [
                strtolower(trim((string) $addon->feature_key)),
                strtolower(trim((string) $addon->slug)),
            ], true);
        });

        if ($addon) {
            return [
                'key' => $key,
                'configured' => true,
                'name' => $addon->addon->name,
                'enabled' => true,
                'value' => null,
            ];
        }

        return [
            'key' => $key,
            'configured' => false,
            'name' => $aliases[0] ?? $key,
            'enabled' => false,
            'value' => null,
        ];
    }

    public function limit(User $user, string $key, ?int $fallback = null): ?int
    {
        $feature = $this->featureByKey($user, $key);
        if (!$feature['enabled']) {
            return 0;
        }

        return $feature['value'] === null ? $fallback : max(0, (int) $feature['value']);
    }

    public function resolved(User $user): array
    {
        $organization = $user->organization;
        $isGlobal = $user->isSuperAdmin() || $user->isGlobalStaff();
        $subscription = $organization?->currentSubscription;
        $status = $isGlobal
            ? 'active'
            : ($user->subscriptionStatus());
        $subscriptionInPeriod = $subscription
            && (!$subscription->current_period_start || now()->greaterThanOrEqualTo($subscription->current_period_start))
            && (!$subscription->current_period_end || now()->lessThanOrEqualTo($subscription->current_period_end));
        $active = $isGlobal
            || ($status === 'trialing' && $user->isTrialActive())
            || ($status === 'active' && $subscriptionInPeriod);
        $plan = $this->plan($user);
        $propertyFeature = $this->featureByKey($user, 'property_listings');
        $propertyLimit = ($propertyFeature['configured'] ?? false)
            ? (($propertyFeature['enabled'] ?? false) ? $propertyFeature['value'] : 0)
            : ($plan?->property_limit ?? 0);
        $staffFeature = $this->featureByKey($user, 'staff_members');
        $staffLimit = ($staffFeature['configured'] ?? false)
            ? (($staffFeature['enabled'] ?? false) ? $staffFeature['value'] : 0)
            : ($plan?->staff_seat_limit ?? 0);

        $features = [];
        foreach (array_keys(self::FEATURE_ALIASES) as $key) {
            $feature = $this->featureByKey($user, $key);
            $features[$key] = [
                'enabled' => $active && (bool) $feature['enabled'],
                'value' => $active ? $feature['value'] : null,
                'configured' => (bool) ($feature['configured'] ?? false),
            ];
        }

        $activeAddons = $subscription?->addons?->loadMissing('addon') ?? collect();
        $activeAddons = $activeAddons->filter(fn (SubscriptionAddon $subscriptionAddon): bool => $subscriptionAddon->isCurrentlyActive());
        foreach ($activeAddons as $subscriptionAddon) {
            $addon = $subscriptionAddon->addon;
            if (!$addon) {
                continue;
            }

            foreach (array_filter([$addon->feature_key, $addon->slug]) as $addonKey) {
                $features[strtolower((string) $addonKey)] = [
                    'enabled' => $active,
                    'value' => null,
                    'configured' => true,
                ];
            }
        }

        // Every Buyers Agent tier includes the agency profile and its logo/banner
        // media, including legacy buyer-agent plans created before this feature
        // was named consistently.
        if (in_array($this->category($user), ['buyers-agent', 'real-estate-agent'], true)) {
            $features['business_profile']['enabled'] = $active;
            $features['buyer_profile']['enabled'] = $active;
        }

        $features['service_management']['enabled'] = $active && ($this->capabilities($user)['business_profile'] ?? false);
        $features['service_enquiry']['enabled'] = $active && ($this->capabilities($user)['service_enquiry'] ?? false);

        $usage = $this->usage(
            $user,
            $active,
            $propertyLimit,
            $staffLimit,
            $features['promo_offers']['value'],
            $features['maximum_images']['value'],
            $activeAddons,
        );

        return [
            'status' => $status,
            'active' => $active,
            'organization_id' => $organization?->id,
            'plan' => $plan ? [
                'id' => $plan->id,
                'name' => $plan->name,
                'family' => $plan->plan_family,
                'currency' => $plan->currency ?? 'AUD',
                'monthly_price' => $plan->monthly_price !== null ? (float) $plan->monthly_price : null,
                'yearly_price' => $plan->discountedYearlyPrice(),
            ] : null,
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'billing_cycle' => $subscription->billing_cycle,
                'current_period_start' => $subscription->current_period_start?->toISOString(),
                'current_period_end' => $subscription->current_period_end?->toISOString(),
            ] : null,
            'limits' => [
                'property_listings' => $active ? (($propertyLimit === null ? null : max(0, (int) $propertyLimit) + $this->addonCapacity($activeAddons, 'properties'))) : 0,
                'staff_members' => $active ? (($staffLimit === null ? null : max(0, (int) $staffLimit) + $this->addonCapacity($activeAddons, 'employees'))) : 0,
                'active_services' => $features['active_services']['value'],
                'images' => $active ? $this->effectiveMediaLimit($features['maximum_images']['value'], $activeAddons, 'images') : 0,
                'videos' => $active ? $this->effectiveMediaLimit($features['maximum_videos']['value'], $activeAddons, 'videos') : 0,
                'reels' => $active ? $this->effectiveCapacity($features['reels']['value'], $activeAddons, 'reels') : 0,
                'service_areas' => $features['service_areas']['value'],
                'service_categories' => $features['service_categories']['value'],
                'projects' => $active ? $this->effectiveCapacity($features['projects']['value'], $activeAddons, 'projects') : 0,
                'home_designs' => $active ? $this->effectiveCapacity($features['home_designs']['value'], $activeAddons, 'home_designs') : 0,
                'design_variants' => $features['design_variants']['value'],
                'display_homes' => $features['display_homes']['value'],
                'house_land_packages' => $features['house_land_packages']['value'],
                'buyer_briefs' => $features['buyer_briefs']['value'],
                'promo_offers' => $features['promo_offers']['value'],
            ],
            'usage' => $usage,
            'usage_reset_at' => ($subscription?->current_period_end ?? $organization?->trial_ends_at)?->toISOString(),
            'features' => $features,
            'capabilities' => $this->capabilities($user),
        ];
    }

    /**
     * The one place that decides who takes a staff seat. The business owner has
     * the "admin" role and does not take one.
     */
    public function staffSeatsUsed(string $organizationId): int
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->whereHas('roles', static fn ($roles) => $roles->where('roles.name', 'admin_staff'))
            ->count();
    }

    private function usage(User $user, bool $active, mixed $propertyLimit, mixed $staffLimit, mixed $promoLimit, mixed $mediaLimit, Collection $activeAddons): array
    {
        $organization = $user->organization;
        if (!$organization) {
            return [];
        }

        $propertyUsed = $organization->propertyListings()->count();
        $staffUsed = $this->staffSeatsUsed($organization->id);
        $promoUsed = PropertyOffer::query()->where('organization_id', $organization->id)->count()
            + ServiceOffer::query()->where('organization_id', $organization->id)->count();

        $mediaUsed = $organization->propertyListings()->withCount('media')->get()->sum('media_count')
            + $organization->builderProjects()->withCount('media')->get()->sum('media_count')
            + $organization->homeDesigns()->withCount('media')->get()->sum('media_count')
            + $organization->displayHomes()->withCount('media')->get()->sum('media_count')
            + $organization->houseLandPackages()->withCount('media')->get()->sum('media_count')
            + $organization->agentProfiles()->withCount('media')->get()->sum('media_count')
            + ($organization->builderProfile()->withCount('media')->first()?->media_count ?? 0)
            + $organization->ownedServices()->withCount('media')->get()->sum('media_count');

        $propertyLimit = $active ? ($propertyLimit === null ? null : max(0, (int) $propertyLimit) + $this->addonCapacity($activeAddons, 'properties')) : 0;
        $staffLimit = $active ? ($staffLimit === null ? null : max(0, (int) $staffLimit) + $this->addonCapacity($activeAddons, 'employees')) : 0;
        $promoLimit = $active ? $this->effectiveCapacity($promoLimit, $activeAddons, 'promo_offers') : 0;
        $mediaLimit = $active ? $this->effectiveMediaLimit($mediaLimit, $activeAddons, 'images') : 0;

        return [
            'property_listings' => $this->metric($propertyUsed, $propertyLimit),
            'staff_members' => $this->metric($staffUsed, $staffLimit),
            'promo_offers' => $this->metric($promoUsed, $promoLimit),
            'media_assets' => $this->metric($mediaUsed, $mediaLimit),
        ];
    }

    private function metric(int $used, mixed $limit): array
    {
        $normalizedLimit = $limit === null ? null : max(0, (int) $limit);
        $remaining = $normalizedLimit === null ? null : max(0, $normalizedLimit - $used);
        $percentage = $normalizedLimit === null || $normalizedLimit === 0
            ? 0
            : min(100, (int) round(($used / $normalizedLimit) * 100));

        return ['used' => $used, 'limit' => $normalizedLimit, 'remaining' => $remaining, 'percentage' => $percentage];
    }

    /**
     * Add-on limits are capacity per purchased unit. Quantity is deliberately
     * applied here so the backend remains authoritative for effective limits.
     */
    private function addonCapacity(Collection $activeAddons, string $limitKey): int
    {
        return (int) $activeAddons->sum(
            fn (SubscriptionAddon $subscriptionAddon): int => max(0, (int) $subscriptionAddon->quantity)
                * max(0, (int) data_get($subscriptionAddon->addon?->limits, $limitKey, 0))
        );
    }

    private function effectiveCapacity(mixed $base, Collection $activeAddons, string $limitKey): ?int
    {
        if ($base === null) {
            return null;
        }

        return max(0, (int) $base) + $this->addonCapacity($activeAddons, $limitKey);
    }

    private function effectiveMediaLimit(mixed $base, Collection $activeAddons, string $limitKey): ?int
    {
        if ($base === null) {
            return $this->addonCapacity($activeAddons, $limitKey) > 0 ? $this->addonCapacity($activeAddons, $limitKey) : null;
        }

        return max(0, (int) $base) + $this->addonCapacity($activeAddons, $limitKey);
    }

    public function enabledFeatures(User $user): array
    {
        return collect($this->plan($user)?->features ?? [])
            ->filter(fn (array $feature): bool => (bool) ($feature['enabled'] ?? false))
            ->mapWithKeys(fn (array $feature): array => [
                (string) ($feature['name'] ?? '') => $feature['value'] ?? true,
            ])
            ->filter(fn (mixed $value, string $name): bool => $name !== '')
            ->all();
    }

    public function capabilities(User $user): array
    {
        $category = $this->category($user);
        $features = $this->enabledFeatures($user);
        $addonKeys = $user->organization?->currentSubscription?->addons
            ?->filter(fn (SubscriptionAddon $subscriptionAddon): bool => $subscriptionAddon->isCurrentlyActive())
            ?->map(fn ($subscriptionAddon): array => [
                strtolower(trim((string) $subscriptionAddon->addon?->feature_key)),
                strtolower(trim((string) $subscriptionAddon->addon?->slug)),
            ])
            ->flatten()
            ->filter()
            ->unique()
            ->values()
            ->all() ?? [];
        $hasAddon = static fn (string $key): bool => in_array(strtolower($key), $addonKeys, true);

        // Compatibility for pre-taxonomy tenant accounts created during the
        // trial flow. Canonical four-category accounts always require a plan
        // feature; these aliases are not used by demo organizations.
        $legacyTrial = !$this->plan($user) && in_array($user->organization?->organizationType?->slug, ['property-management', 'solo-traders'], true);

        return match ($category) {
            'real-estate' => [
                'property_management' => $legacyTrial || isset($features['Property Listings']) || $hasAddon('property_management'),
                'property_map' => $legacyTrial || isset($features['Map and List Views']) || $hasAddon('map-view'),
                'property_enquiries' => $legacyTrial || isset($features['Buyer Enquiry Forms']),
                'analytics' => isset($features['Analytics Dashboard']),
            ],
            'buyers-agent', 'real-estate-agent' => [
                'business_profile' => isset($features['Business Profile']) || isset($features['Professional Agency Profile']),
                'buyer_profile' => isset($features['Business Profile']) || isset($features['Professional Agency Profile']),
                'service_areas' => isset($features['Service Areas']) || isset($features['Suburb Coverage']),
                'buyer_briefs' => isset($features['Buyer Briefs']),
                'saved_searches' => isset($features['Saved Searches']),
                'property_shortlists' => isset($features['Property Shortlists']),
                'buyer_enquiries' => isset($features['Lead Inbox']),
                'analytics' => isset($features['Analytics Dashboard']),
            ],
            'builders' => [
                'projects' => isset($features['Projects']),
                'project_listings' => isset($features['Project Listings']),
                'tender_management' => isset($features['Tender Management']),
                'site_notes' => isset($features['Site Notes']),
                'enquiries' => isset($features['Lead Inbox']),
                'analytics' => isset($features['Analytics Dashboard']),
            ],
            'trades-professionals' => [
                'business_profile' => $legacyTrial || isset($features['Business Profile']) || $hasAddon('branding') || $hasAddon('service_management'),
                'service_enquiry' => $legacyTrial || isset($features['Lead History']) || isset($features['Service Enquiry']) || $hasAddon('service_management'),
                'service_areas' => $legacyTrial || isset($features['Service Areas']),
                'service_categories' => $legacyTrial || isset($features['Service Categories']),
                'service_map' => $legacyTrial || isset($features['Map and List Views']),
                'analytics' => isset($features['Performance Analytics']),
            ],
            default => [],
        };
    }
    /**
     * Return the existing service taxonomy entries available under the
     * organisation's active plan. The Service Categories feature controls
     * how many catalog entries may be used.
     */
    public function serviceCatalog(User $user): Collection
    {
        if ($user->isSuperAdmin() || $user->isGlobalStaff()) {
            return Service::query()
                ->where('is_active', true)
                ->whereHas('organizationType', fn ($typeQuery) => $typeQuery->whereIn('slug', ['trades-professionals', 'solo-traders']))
                ->orderBy('name')
                ->get();
        }

        return $user->organization ? $this->serviceCatalogForOrganization($user->organization) : collect();
    }

    public function serviceCatalogForOrganization(Organization $organization): Collection
    {
        $organization->loadMissing('organizationType');
        if (!in_array($organization->organizationType?->slug, ['trades-professionals', 'solo-traders'], true)) {
            return collect();
        }

        $subscription = $organization->currentSubscription;
        $active = in_array($subscription?->status, ['active', 'trialing'], true)
            || ($organization->trial_ends_at && now()->lessThanOrEqualTo($organization->trial_ends_at));
        if (!$active || !$organization->type_id || !$organization->plan) {
            return collect();
        }

        $feature = collect($organization->plan->features ?? [])->first(
            fn (array $item): bool => strcasecmp((string) ($item['name'] ?? ''), 'Service Categories') === 0
        );
        if (!($feature['enabled'] ?? false)) {
            return collect();
        }

        $limit = array_key_exists('value', $feature) && $feature['value'] !== null ? max(0, (int) $feature['value']) : null;
        $configuredSlugs = ServiceCategory::query()
            ->where('is_active', true)
            ->pluck('slug')
            ->filter()
            ->values();
        $query = Service::query()
            ->where('is_active', true)
            ->where('type_id', $organization->type_id)
            ->when($configuredSlugs->isNotEmpty(), fn ($serviceQuery) => $serviceQuery->whereIn('slug', $configuredSlugs))
            ->orderBy('name');

        return $limit === null ? $query->get() : $query->limit($limit)->get();
    }

    public function serviceCategoryAllowedForOrganization(Organization $organization, ?string $value): bool
    {
        // A trade/professional account is onboarded against one business
        // category. Keep every service and public search result inside that
        // category, regardless of legacy service records or plan limits.
        if ($organization->service_category_id) {
            $organization->loadMissing('serviceCategory');
            $needle = mb_strtolower(trim((string) $value));
            $category = $organization->serviceCategory;
            return $category !== null && in_array($needle, [
                mb_strtolower((string) $category->id),
                mb_strtolower((string) $category->slug),
                mb_strtolower((string) $category->name),
            ], true);
        }

        // Legacy trial organisations predate plan-backed category entitlements.
        if (!$organization->plan_id) {
            return true;
        }

        $feature = collect($organization->plan?->features ?? [])->first(
            fn (array $item): bool => strcasecmp((string) ($item['name'] ?? ''), 'Service Categories') === 0
        );
        if ($feature === null) {
            return true;
        }
        if (!($feature['enabled'] ?? false)) {
            return false;
        }

        $needle = mb_strtolower(trim((string) $value));
        // New services are linked directly to the managed category record.
        // Resolve that record first so newly-created categories remain visible
        // even when there is no legacy catalogue Service row with the same slug.
        $managedCategory = ServiceCategory::query()
            ->where('is_active', true)
            ->where(function ($query) use ($needle): void {
                $query->whereRaw('LOWER(slug) = ?', [$needle])
                    ->orWhereRaw('LOWER(name) = ?', [$needle]);
            })
            ->first();
        if ($managedCategory) {
            $limit = array_key_exists('value', $feature) && $feature['value'] !== null
                ? max(0, (int) $feature['value'])
                : null;
            if ($limit === null) {
                return true;
            }

            $allowedIds = ServiceCategory::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->limit($limit)
                ->pluck('id');

            return $allowedIds->contains($managedCategory->id);
        }

        return $needle !== '' && $this->serviceCatalogForOrganization($organization)->contains(
            fn (Service $service): bool => in_array($needle, array_filter([
                mb_strtolower((string) $service->slug),
                mb_strtolower((string) $service->category),
                mb_strtolower((string) $service->name),
            ]), true)
        );
    }

    public function resolveServiceCatalogEntry(User $user, ?string $value): ?Service
    {
        $needle = mb_strtolower(trim((string) $value));
        if ($needle === '') {
            return null;
        }

        return $this->serviceCatalog($user)->first(function (Service $service) use ($needle): bool {
            return in_array($needle, array_filter([
                mb_strtolower((string) $service->slug),
                mb_strtolower((string) $service->category),
                mb_strtolower((string) $service->name),
            ]), true);
        });
    }

}
