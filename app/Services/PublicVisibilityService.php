<?php

namespace App\Services;

use App\Models\AgentProfile;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\BuilderProject;
use App\Models\BuilderProfile;
use App\Models\HomeDesign;
use App\Models\MarketingReel;
use App\Models\Media;
use App\Models\Organization;
use App\Models\PropertyListing;
use App\Models\Service;
use App\Support\Business\PlanCapabilityResolver;
use App\Support\Properties\PropertyWorkflow;

class PublicVisibilityService
{
    private const PUBLIC_DOCUMENT_CATEGORIES = [
        'information_pack',
        'design_brochure',
        'collection_brochure',
        'standard_inclusions',
        'upgrade_package',
        'technical_specification',
    ];

    public function __construct(private readonly PlanCapabilityResolver $planCapabilities) {}

    public function organization(?Organization $organization): bool
    {
        return $organization !== null
            && $organization->organizationType?->is_active === true
            && $this->builderOrganization($organization);
    }

    public function builderOrganization(?Organization $organization): bool
    {
        if (!$organization || !$organization->organizationType?->is_active) {
            return false;
        }

        if ($organization->organizationType->capability_profile !== 'builder') {
            return true;
        }

        return !$organization->builderProfile
            || (bool) $organization->builderProfile->is_published
            || $organization->propertyListings()->visibleToSeekers()->exists();
    }

    public function property(PropertyListing $property): bool
    {
        return PropertyListing::query()
            ->visibleToSeekers()
            ->whereKey($property->getKey())
            ->whereHas('organization.organizationType', fn ($type) => $type->where('is_active', true))
            ->exists();
    }

    public function service(Service $service): bool
    {
        return (bool) $service->is_active
            && $service->organization !== null
            && (bool) $service->organization->is_verified
            && $this->organization($service->organization)
            && $this->planCapabilities->serviceCategoryAllowedForOrganization(
                $service->organization,
                $service->slug ?: $service->category,
            );
    }

    public function agent(AgentProfile $agent): bool
    {
        return AgentProfile::query()
            ->publiclyVisible()
            ->whereKey($agent->getKey())
            ->whereHas('organization.organizationType', fn ($type) => $type->where('is_active', true))
            ->exists();
    }

    public function builderProject(BuilderProject $project): bool
    {
        return $project->status === PropertyWorkflow::STATUS_PUBLISHED
            && $this->builderOrganization($project->organization);
    }

    public function homeDesign(HomeDesign $design): bool
    {
        return $design->status === PropertyWorkflow::STATUS_PUBLISHED
            && $this->builderOrganization($design->organization);
    }

    public function builderProfile(BuilderProfile $profile): bool
    {
        return (bool) $profile->is_published
            && $this->planCapabilities->organizationFeatureEnabled($profile->organization, 'business_profile')
            && $this->builderOrganization($profile->organization);
    }

    public function displayHome(BuilderDisplayHome $displayHome): bool
    {
        return $displayHome->status === 'published'
            && !(bool) $displayHome->is_temporarily_closed
            && (!$displayHome->homeDesign || $this->homeDesign($displayHome->homeDesign))
            && $this->builderOrganization($displayHome->organization);
    }

    public function houseLandPackage(BuilderHouseLandPackage $package): bool
    {
        return $package->status === 'published'
            && in_array($package->availability_status, ['available', 'reserved'], true)
            && (!$package->homeDesign || $this->homeDesign($package->homeDesign))
            && $this->builderOrganization($package->organization);
    }

    public function media(Media $media): bool
    {
        // Only explicitly public catalogue-document categories may be served.
        // General/internal and verification documents remain private.
        if ($media->media_type === 'document' && !in_array($media->document_category, self::PUBLIC_DOCUMENT_CATEGORIES, true)) {
            return false;
        }

        $parents = array_values(array_filter([
            $media->propertyListing ? ['kind' => 'property', 'model' => $media->propertyListing] : null,
            $media->builderProject ? ['kind' => 'builder_project', 'model' => $media->builderProject] : null,
            $media->homeDesign ? ['kind' => 'home_design', 'model' => $media->homeDesign] : null,
            $media->builderProfile ? ['kind' => 'builder_profile', 'model' => $media->builderProfile] : null,
            $media->displayHome ? ['kind' => 'display_home', 'model' => $media->displayHome] : null,
            $media->houseLandPackage ? ['kind' => 'house_land_package', 'model' => $media->houseLandPackage] : null,
            $media->agentProfile ? ['kind' => 'agent', 'model' => $media->agentProfile] : null,
        ]));

        if (count($parents) !== 1) {
            return false;
        }

        return match ($parents[0]['kind']) {
            'property' => $this->property($parents[0]['model']),
            'builder_project' => $this->builderProject($parents[0]['model']),
            'home_design' => $this->homeDesign($parents[0]['model']),
            'builder_profile' => $this->builderProfile($parents[0]['model']),
            'display_home' => $this->displayHome($parents[0]['model']),
            'house_land_package' => $this->houseLandPackage($parents[0]['model']),
            'agent' => $this->agent($parents[0]['model']),
            default => false,
        };
    }

    public function serviceMediaPublic(Service $service): bool
    {
        // Organization detail pages expose active services after applying the
        // organization's public visibility rules. Keep the media endpoint in
        // sync with that public service list; subscription media limits are
        // applied by the public resources before media URLs are returned.
        return (bool) $service->is_active
            && $service->organization !== null
            && (bool) $service->organization->is_verified
            && $this->organization($service->organization);
    }

    public function target(object $target): bool
    {
        return match (true) {
            $target instanceof PropertyListing => $this->property($target),
            $target instanceof Service => $this->service($target),
            $target instanceof HomeDesign => $this->homeDesign($target),
            $target instanceof AgentProfile => $this->agent($target),
            $target instanceof Organization => $this->organization($target),
            default => false,
        };
    }

    public function reel(MarketingReel $reel): bool
    {
        if (!$reel->model || !$reel->organization || (string) $reel->organization_id !== (string) $this->parentOrganizationId($reel->model)) {
            return false;
        }

        return match (true) {
            $reel->model instanceof Organization => $this->organization($reel->model),
            $reel->model instanceof PropertyListing => $this->property($reel->model),
            $reel->model instanceof Service => $this->service($reel->model),
            $reel->model instanceof AgentProfile => $this->agent($reel->model),
            $reel->model instanceof BuilderProject => $this->builderProject($reel->model),
            $reel->model instanceof HomeDesign => $this->homeDesign($reel->model),
            $reel->model instanceof BuilderDisplayHome => $this->displayHome($reel->model),
            $reel->model instanceof BuilderHouseLandPackage => $this->houseLandPackage($reel->model),
            default => false,
        };
    }

    private function parentOrganizationId(object $parent): ?string
    {
        if ($parent instanceof Organization) return (string) $parent->getKey();
        return isset($parent->organization_id) ? (string) $parent->organization_id : (isset($parent->org_id) ? (string) $parent->org_id : null);
    }
}
