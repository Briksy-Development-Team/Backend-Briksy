<?php

namespace App\Http\Resources\Seeker;

use App\Http\Resources\MarketingReelResource;
use App\Services\PublicMediaEntitlementService;
use App\Support\Properties\PropertyTypeApplicability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PropertyListingResource extends JsonResource
{
    private function organizationMediaUrl(Request $request, ?string $url, ?string $organizationId, string $type): ?string
    {
        if (!$url || !$organizationId) {
            return null;
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return rtrim($request->getSchemeAndHttpHost(), '/').$url;
        }

        $version = $this->organization?->updated_at?->timestamp;

        return rtrim($request->getSchemeAndHttpHost(), '/').'/api/organization-media/'.$organizationId.'/'.$type.'?v='.rawurlencode((string) ($version ?? 0));
    }

    private function normalizeMediaUrl(Request $request, ?string $url, ?string $mediaId = null): ?string
    {
        if (! $url) {
            return null;
        }

        $publicMediaUrl = $mediaId ? rtrim($request->getSchemeAndHttpHost(), '/')."/api/media/{$mediaId}" : null;

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $path = parse_url($url, PHP_URL_PATH);

            if (is_string($path) && str_contains($path, '/storage/')) {
                return $publicMediaUrl ?? rtrim($request->getSchemeAndHttpHost(), '/').$path;
            }

            return $url;
        }

        if (str_starts_with($url, '/')) {
            if (str_contains($url, '/storage/')) {
                return $publicMediaUrl ?? rtrim($request->getSchemeAndHttpHost(), '/').$url;
            }

            return rtrim($request->getSchemeAndHttpHost(), '/').$url;
        }

        return $publicMediaUrl ?? rtrim($request->getSchemeAndHttpHost(), '/').'/'.ltrim($url, '/');
    }

    public function toArray(Request $request): array
    {
        $measurements = PropertyTypeApplicability::measurements($this->propertyType);
        $media = $this->whenLoaded('media', fn () => $this->media);
        $entitlements = app(PublicMediaEntitlementService::class);
        $images = $media instanceof \Illuminate\Support\Collection ? $media->where('media_type', 'image')->values() : collect();
        $videos = $media instanceof \Illuminate\Support\Collection ? $media->where('media_type', 'video')->values() : collect();
        $floorplan = $media instanceof \Illuminate\Support\Collection ? $media->firstWhere('media_type', 'floorplan') : null;
        // Uploaded property images remain visible on published listings. The
        // entitlement is enforced at upload time; filtering existing images
        // here caused the public API to return images: [] while admin still
        // showed the stored media.
        $videos = $entitlements->take($videos, $entitlements->limitFor($this->organization, 'property', 'video'));
        $visibleMedia = $images->concat($videos);

        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'display_id' => $this->generated_id ?: $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'address' => $this->address,
            'full_address' => $this->full_address,
            'status' => $this->status,
            'is_favourite' => (bool) ($this->is_favourite ?? false),
            'is_briksy_exclusive' => $this->organization
                ? app(\App\Support\Business\PlanCapabilityResolver::class)->organizationAddonFeatureEnabled($this->organization, 'briksy_exclusive')
                : false,
            'listing_purpose' => $this->listing_purpose,
            'transaction_status' => $this->transaction_status,
            'is_auction' => (bool) $this->is_auction,
            'auction_details' => $this->when((bool) $this->is_auction, function (): array {
                return array_filter([
                    'date' => $this->auction_date?->format('Y-m-d'),
                    'time' => $this->auction_time ? substr((string) $this->auction_time, 0, 5) : null,
                    'venue' => $this->auction_venue,
                    'auctioneer' => $this->auctioneer,
                    'contact' => $this->auction_contact,
                    'description' => $this->auction_description,
                ], static fn ($value): bool => filled($value));
            }),
            'property_category' => $this->propertyType?->category,
            'price' => $this->price !== null ? (float) $this->price : null,
            'pricing_type' => $this->pricing_type ?: 'fixed',
            'price_min' => $this->price_min !== null ? (float) $this->price_min : null,
            'price_max' => $this->price_max !== null ? (float) $this->price_max : null,
            'property_type' => $this->whenLoaded('propertyType', fn (): ?array => $this->propertyType ? ['name' => $this->propertyType->name, 'slug' => $this->propertyType->slug, 'category' => $this->propertyType->category] : null),
            'bedroom_option' => in_array('bedroom_option', $measurements, true) ? $this->bedroom_option : null,
            'bathroom_option' => in_array('bathroom_option', $measurements, true) ? $this->bathroom_option : null,
            'floor_area_sqm' => in_array('floor_area_sqm', $measurements, true) && $this->floor_area_sqm !== null ? (float) $this->floor_area_sqm : null,
            'carpet_area' => in_array('carpet_area', $measurements, true) && $this->carpet_area !== null ? (float) $this->carpet_area : null,
            'carpet_area_unit' => $this->carpet_area_unit ?: 'sqm',
            'land_area_sqm' => in_array('land_area_sqm', $measurements, true) && $this->land_area_sqm !== null ? (float) $this->land_area_sqm : null,
            'land_area_unit' => $this->land_area_unit ?: 'sqm',
            'floor_area_unit' => $this->floor_area_unit ?: 'sqm',
            'car_space_option' => in_array('car_space_option', $measurements, true) ? $this->car_space_option : null,
            'features' => $this->whenLoaded('features', fn (): array => $this->features->map(fn ($feature): array => ['id' => $feature->id, 'name' => $feature->name, 'slug' => $feature->slug, 'category' => $feature->group?->name, 'category_slug' => $feature->group?->slug, 'value_type' => $feature->value_type ?: 'boolean', 'quantity' => $feature->pivot?->quantity !== null ? (float) $feature->pivot->quantity : null, 'quantity_is_minimum' => (bool) ($feature->pivot?->quantity_is_minimum ?? false)])->values()->all()),
            'rating' => (float) $this->avg_prop_rating,
            'location_verified' => (bool) $this->location_verified,
            'location' => [
                'suburb' => $this->suburb,
                'postcode' => $this->postcode,
                'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
                'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
                'state' => $this->state,
            ],
            'distance_km' => $this->distance_km !== null ? round((float) $this->distance_km, 2) : null,
            'organization' => $this->whenLoaded('organization', function () use ($request): array {
                return [
                    'id' => $this->organization?->id,
                    'name' => $this->organization?->name,
                    'slug' => $this->organization?->slug,
                    'logo_url' => $this->organizationMediaUrl($request, $this->organization?->logo_url, $this->organization?->id, 'profile'),
                    'banner_url' => $this->organizationMediaUrl($request, $this->organization?->banner_url, $this->organization?->id, 'banner'),
                    'type' => $this->organization?->organizationType?->name,
                    'is_verified' => (bool) $this->organization?->is_verified
                        && $this->organization
                        && app(\App\Support\Business\PlanCapabilityResolver::class)->organizationFeatureEnabled($this->organization, 'verified_badge'),
                ];
            }),
            'agents' => $this->whenLoaded('agentProfiles', fn (): array => $this->agentProfiles
                ->filter(fn ($agent): bool => $agent->status === 'published' && $agent->is_visible)
                ->map(fn ($agent): array => [
                    'id' => $agent->id,
                    'slug' => $agent->slug,
                    'name' => $agent->display_name ?: $agent->user?->display_name ?: $agent->user?->name,
                    'designation' => $agent->designation,
                    'phone' => $agent->professional_phone,
                    'email' => $agent->professional_email,
                    'photo_url' => $agent->media?->firstWhere('media_type', 'agent_photo') ? url('/api/media/'.$agent->media->firstWhere('media_type', 'agent_photo')->id) : null,
                    'organization' => $agent->organization ? ['id' => $agent->organization->id, 'name' => $agent->organization->name, 'slug' => $agent->organization->slug] : null,
                ])->values()->all()),
            'creator' => $this->whenLoaded('creator', function (): ?array {
                return $this->creator ? [
                    'id' => $this->creator->id,
                    'name' => $this->creator->display_name ?: $this->creator->name,
                    'email' => $this->creator->email,
                    'mobile_number' => $this->creator->mobile_number,
                ] : null;
            }),
            'media' => $this->whenLoaded('media', function () use ($request, $visibleMedia): array {
                return $visibleMedia
                    ->map(fn ($media): array => [
                        'id' => $media->id,
                        'url' => $this->normalizeMediaUrl($request, $media->file_url, (string) $media->id),
                        'type' => $media->media_type,
                        'is_primary' => (bool) $media->is_primary,
                    ])
                    ->values()
                    ->all();
            }),
            'images' => $this->whenLoaded('media', fn (): array => $visibleMedia
                ->where('media_type', 'image')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $this->normalizeMediaUrl($request, $media->file_url, (string) $media->id),
                    'is_primary' => (bool) $media->is_primary,
                ])->values()->all()),
            'videos' => $this->whenLoaded('media', fn (): array => $visibleMedia
                ->where('media_type', 'video')
                ->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $this->normalizeMediaUrl($request, $media->file_url, (string) $media->id),
                    'is_primary' => (bool) $media->is_primary,
                ])->values()->all()),
            'shorts' => $this->whenLoaded('marketingReels', fn (): array => MarketingReelResource::collection($this->marketingReels)->resolve()),
            'floorplan' => $this->whenLoaded('media', fn (): ?array => $floorplan ? [
                'id' => $floorplan->id,
                'url' => $this->normalizeMediaUrl($request, $floorplan->file_url, (string) $floorplan->id),
            ] : null),
            'has_briksy_exclusive_offer' => $this->whenLoaded('offers', fn (): bool => $this->offers->contains(fn ($offer): bool => (bool) $offer->is_active), false),
            'briksy_exclusive_offers' => $this->whenLoaded('offers', fn (): array => $this->offers
                ->where('is_active', true)
                ->map(fn ($offer): array => [
                    'id' => $offer->id,
                    'title' => $offer->title,
                    'tag_label' => $offer->tag_label,
                    'summary' => $offer->summary,
                    'description' => $offer->description,
                    'highlights' => $offer->highlights ?? [],
                    'terms' => $offer->terms,
                    'starts_at' => $offer->starts_at?->toISOString(),
                    'ends_at' => $offer->ends_at?->toISOString(),
                ])
                ->values()
                ->all(), []),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
