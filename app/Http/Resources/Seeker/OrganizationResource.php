<?php

namespace App\Http\Resources\Seeker;

use App\Http\Resources\MarketingReelResource;
use App\Services\PublicMediaEntitlementService;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationResource extends JsonResource
{
    private function mediaUrl(Request $request, ?string $url, string $type): ?string
    {
        if (!$url) {
            return null;
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return rtrim($request->getSchemeAndHttpHost(), '/').$url;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/').'/api/organization-media/'.$this->id.'/'.$type.'?v='.rawurlencode((string) ($this->updated_at?->timestamp ?? time()));
    }

    private function serviceMediaUrl(Request $request, string $mediaId, ?string $url = null): string
    {
        if ($url && filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/').'/api/service-media/'.$mediaId;
    }

    public function toArray(Request $request): array
    {
        $planCapabilities = app(PlanCapabilityResolver::class);
        $verifiedBadgeEntitled = $planCapabilities->organizationFeatureEnabled($this->resource, 'verified_badge');
        $businessProfileEntitled = $planCapabilities->organizationFeatureEnabled($this->resource, 'business_profile');

        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'logo_url' => $this->mediaUrl($request, $this->logo_url, 'profile'),
            'banner_url' => $this->mediaUrl($request, $this->banner_url, 'banner'),
            'abn' => $this->abn,
            'rating' => (float) $this->avg_org_rating,
            'reviews_count' => $this->relationLoaded('reviews')
                ? $this->reviews->count()
                : (int) ($this->reviews_count ?? 0),
            'reviews' => $this->whenLoaded('reviews', fn (): array => $this->reviews
                ->map(fn ($review): array => [
                    'id' => $review->id,
                    'author' => $review->user?->display_name ?: $review->user?->name ?: 'Briksy customer',
                    'context' => $review->propertyListing?->title,
                    'rating' => (int) $review->rating,
                    'text' => $review->comment,
                ])->values()->all()),
            'ranking_priority' => $this->ranking_priority,
            'is_verified' => $verifiedBadgeEntitled && (bool) $this->is_verified,
            'verified_badge_entitled' => $verifiedBadgeEntitled,
            'business_profile_available' => $businessProfileEntitled,
            'description' => $this->description,
            'website' => $this->website,
            'google_reviews_url' => $this->google_reviews_url,
            'social_links' => $this->social_links ?? [],
            'service_areas' => $this->service_areas ?? [],
            'opening_hours' => $this->opening_hours,
            'intro_video_url' => $this->intro_video_url,
            'reel_urls' => $this->reel_urls ?? [],
            'builder_profile' => $this->whenLoaded('builderProfile', fn (): ?array => $businessProfileEntitled && $this->builderProfile && $this->builderProfile->is_published ? [
                'tagline' => $this->builderProfile->tagline,
                'short_introduction' => $this->builderProfile->short_introduction,
                'company_description' => $this->builderProfile->company_description,
                'specialisations' => $this->builderProfile->specialisations ?? [],
                'service_areas' => $this->builderProfile->service_areas ?? [],
                'brand_colours' => $this->builderProfile->brand_colours ?? [],
                'website' => $this->builderProfile->website ?: $this->website,
                'google_reviews_url' => $this->builderProfile->google_reviews_url ?: $this->google_reviews_url,
                'social_links' => $this->builderProfile->social_links ?? $this->social_links ?? [],
                'abn' => $this->builderProfile->abn ?: $this->abn,
                'acn' => $this->builderProfile->acn,
                'licence_number' => $this->builderProfile->licence_number,
                'years_in_business' => $this->builderProfile->years_in_business,
                'verification_status' => $this->builderProfile->verification_status,
                'faqs' => $this->builderProfile->faqs ?? [],
                'information_packs' => $this->builderProfile->relationLoaded('media') ? $this->builderProfile->media->where('media_type', 'document')->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => url('/api/media/' . $media->id),
                    'name' => basename((string) $media->file_url),
                    'category' => $media->document_category ?? 'general',
                ])->values()->all() : [],
            ] : null),
            'agents' => $this->whenLoaded('publicAgentProfiles', fn (): array => $this->publicAgentProfiles->map(fn ($agent): array => [
                'id' => $agent->id,
                'slug' => $agent->slug,
                'display_name' => $agent->display_name ?: $agent->user?->display_name ?: $agent->user?->name,
                'designation' => $agent->designation,
                'short_introduction' => $agent->short_introduction,
                'photo_url' => $agent->media?->firstWhere('media_type', 'agent_photo') ? url('/api/media/'.$agent->media->firstWhere('media_type', 'agent_photo')->id) : null,
                'specialisations' => $agent->specialisations ?? [],
                'service_areas' => $agent->service_areas ?? [],
                'years_experience' => $agent->years_experience,
                'assigned_property_count' => (int) ($agent->properties_count ?? 0),
            ])->values()->all()),
            'shorts' => $this->whenLoaded('marketingReels', fn (): array => MarketingReelResource::collection($this->marketingReels)->resolve()),
            'is_favourite' => (bool) ($this->is_favourite ?? false),
            'is_briksy_exclusive' => app(PlanCapabilityResolver::class)->organizationAddonFeatureEnabled($this->resource, 'briksy_exclusive'),
            'address' => $this->address,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'distance_km' => $this->distance_km !== null ? round((float) $this->distance_km, 2) : null,
            'contact' => [
                'email' => $this->contact_email,
                'phone' => $this->contact_phone,
            ],
            'type' => $this->whenLoaded('organizationType', fn (): ?array => $this->organizationType ? [
                'id' => $this->organizationType->id,
                'name' => $this->organizationType->name,
                'slug' => $this->organizationType->slug,
                'module' => $this->organizationType->module,
                'label' => $this->organizationType->label,
                'capability_profile' => $this->organizationType->capability_profile,
                'is_active' => (bool) ($this->organizationType->is_active ?? true),
            ] : null),
            'services' => $this->when(
                $this->relationLoaded('services') || $this->relationLoaded('ownedServices'),
                function () use ($request): array {
                    $services = collect();

                    if ($this->relationLoaded('services')) {
                        $services = $services->concat($this->services);
                    }

                    if ($this->relationLoaded('ownedServices')) {
                        $services = $services->concat($this->ownedServices);
                    }

                    return $services
                ->filter(fn ($service): bool => (bool) $service->is_active)
                ->unique('id')
                ->map(fn ($service): array => [
                    'images' => $this->serviceMedia($request, $service, 'image'),
                    'videos' => $this->serviceMedia($request, $service, 'video'),
                    'id' => $service->id,
                    'name' => $service->serviceCategory?->name ?: $service->name,
                    'category' => $service->serviceCategory?->name ?: $service->category,
                    'service_category_id' => $service->service_category_id,
                    'slug' => $service->slug,
                    'description' => $service->pivot?->description ?? $service->description,
                    'starting_price' => $service->pivot?->starting_price !== null
                        ? (float) $service->pivot->starting_price
                        : ($service->rate_from !== null ? (float) $service->rate_from : null),
                    'rate_from' => $service->rate_from !== null ? (float) $service->rate_from : null,
                    'rate_to' => $service->rate_to !== null ? (float) $service->rate_to : null,
                    'service_area' => $service->service_area,
                    'service_area_geometry' => $service->service_area_geometry,
                ])->values()->all();
                },
                []
            ),
            'service_groups' => $this->whenLoaded('serviceGroups', fn (): array => $this->serviceGroups
                ->map(fn ($group): array => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'slug' => $group->slug,
                    'package_price' => $group->pivot?->package_price !== null ? (float) $group->pivot->package_price : null,
                ])->values()->all()),
        ];
    }

    private function serviceMedia(Request $request, mixed $service, string $mediaType): array
    {
        $media = $service->relationLoaded('media') ? $service->media : collect();
        $entitlements = app(PublicMediaEntitlementService::class);
        $visibleMedia = $entitlements->take(
            $media->where('media_type', $mediaType)->values(),
            $entitlements->limitFor($this->resource, 'service', $mediaType),
        );

        return $visibleMedia->map(fn ($item): array => [
            'id' => $item->id,
            'url' => $this->serviceMediaUrl($request, $item->id, $item->file_url),
            'is_primary' => (bool) $item->is_primary,
            'sort_order' => (int) $item->sort_order,
        ])->values()->all();
    }
}
