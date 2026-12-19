<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\MarketingReelResource;
use App\Support\Properties\PropertyTypeApplicability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminPropertyListingResource extends JsonResource
{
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
        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'display_id' => $this->generated_id ?: $this->id,
            'title' => $this->title,
            'status' => $this->status,
            'listing_purpose' => $this->listing_purpose,
            'transaction_status' => $this->transaction_status,
            'is_auction' => (bool) $this->is_auction,
            'auction_date' => $this->is_auction ? $this->auction_date?->format('Y-m-d') : null,
            'auction_time' => $this->is_auction && $this->auction_time
                ? substr((string) $this->auction_time, 0, 5)
                : null,
            'auction_venue' => $this->is_auction ? $this->auction_venue : null,
            'auctioneer' => $this->is_auction ? $this->auctioneer : null,
            'auction_contact' => $this->is_auction ? $this->auction_contact : null,
            'auction_description' => $this->is_auction ? $this->auction_description : null,
            'property_category' => $this->propertyType?->category,
            'price' => $this->price !== null ? (float) $this->price : null,
            'pricing_type' => $this->pricing_type ?: 'fixed',
            'price_min' => $this->price_min !== null ? (float) $this->price_min : null,
            'price_max' => $this->price_max !== null ? (float) $this->price_max : null,
            'land_area_sqm' => in_array('land_area_sqm', $measurements, true) && $this->land_area_sqm !== null ? (float) $this->land_area_sqm : null,
            'land_area_unit' => $this->land_area_unit ?: 'sqm',
            'floor_area_sqm' => in_array('floor_area_sqm', $measurements, true) && $this->floor_area_sqm !== null ? (float) $this->floor_area_sqm : null,
            'floor_area_unit' => $this->floor_area_unit ?: 'sqm',
            'carpet_area' => in_array('carpet_area', $measurements, true) && $this->carpet_area !== null ? (float) $this->carpet_area : null,
            'carpet_area_unit' => $this->carpet_area_unit ?: 'sqm',
            'bedroom_option' => in_array('bedroom_option', $measurements, true) ? $this->bedroom_option : null,
            'bathroom_option' => in_array('bathroom_option', $measurements, true) ? $this->bathroom_option : null,
            'car_space_option' => in_array('car_space_option', $measurements, true) ? $this->car_space_option : null,
            'description' => $this->description,
            'address' => $this->address,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'full_address' => $this->full_address,
            'formatted_address' => $this->formatted_address,
            'place_id' => $this->place_id,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'rating' => (float) $this->avg_prop_rating,
            'inquiries_count' => (int) ($this->inquiries_count ?? 0),
            'views_count' => (int) ($this->views_count ?? 0),
            'suburb' => $this->suburb,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'country' => $this->country,
            'location_verified' => (bool) $this->location_verified,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'reviewed_by' => $this->reviewed_by,
            'reviewer' => $this->whenLoaded('reviewer', function (): ?array {
                return $this->reviewer ? [
                    'id' => $this->reviewer?->id,
                    'name' => $this->reviewer?->name,
                    'email' => $this->reviewer?->email,
                ] : null;
            }),
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'rejection_reason' => $this->rejection_reason,
            'published_at' => $this->published_at?->toISOString(),
            'location_verified_by' => $this->location_verified_by,
            'location_verifier' => $this->whenLoaded('locationVerifier', function (): ?array {
                return $this->locationVerifier ? [
                    'id' => $this->locationVerifier?->id,
                    'name' => $this->locationVerifier?->name,
                    'email' => $this->locationVerifier?->email,
                ] : null;
            }),
            'location_verified_at' => $this->location_verified_at?->toISOString(),
            'organization_id' => $this->org_id,
            'property_type_id' => $this->property_type_id,
            'property_type' => $this->whenLoaded('propertyType', function (): ?array {
                return $this->propertyType ? [
                    'id' => $this->propertyType?->id,
                    'name' => $this->propertyType?->name,
                    'slug' => $this->propertyType?->slug,
                    'category' => $this->propertyType?->category,
                ] : null;
            }),
            'features' => $this->whenLoaded('features', fn (): array => $this->features->map(fn ($feature): array => [
                'id' => $feature->id,
                'name' => $feature->name,
                'slug' => $feature->slug,
                'group_id' => $feature->group_id,
                'category' => $feature->group?->name,
                'value_type' => $feature->value_type ?: 'boolean',
                'quantity' => $feature->pivot?->quantity !== null ? (float) $feature->pivot->quantity : null,
                'quantity_is_minimum' => (bool) ($feature->pivot?->quantity_is_minimum ?? false),
                'category_slug' => $feature->group?->slug,
            ])->values()->all()),
            'images' => $this->whenLoaded('media', function () use ($request): array {
                return $this->media
                    ->where('media_type', 'image')
                    ->map(fn ($media): array => [
                        'id' => $media->id,
                        'url' => $this->normalizeMediaUrl($request, $media->file_url, (string) $media->id),
                        'is_primary' => (bool) $media->is_primary,
                        'sort_order' => (int) $media->sort_order,
                    ])
                    ->values()
                    ->all();
            }),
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
                    'creator' => $offer->relationLoaded('creator') && $offer->creator ? [
                        'id' => $offer->creator->id,
                        'name' => $offer->creator->name,
                        'email' => $offer->creator->email,
                    ] : null,
                ])
                ->values()
                ->all(), []),
            'videos' => $this->whenLoaded('media', function () use ($request): array {
                return $this->media
                    ->where('media_type', 'video')
                    ->map(fn ($media): array => [
                        'id' => $media->id,
                        'url' => $this->normalizeMediaUrl($request, $media->file_url, (string) $media->id),
                        'is_primary' => (bool) $media->is_primary,
                        'sort_order' => (int) $media->sort_order,
                    ])
                    ->values()
                    ->all();
            }),
            'shorts' => $this->whenLoaded('marketingReels', fn (): array => MarketingReelResource::collection($this->marketingReels)->resolve()),
            'organization' => $this->whenLoaded('organization', function (): array {
                return [
                    'id' => $this->organization?->id,
                    'name' => $this->organization?->name,
                    'slug' => $this->organization?->slug,
                    'is_verified' => (bool) $this->organization?->is_verified,
                ];
            }),
            'agents' => $this->whenLoaded('agentProfiles', fn (): array => $this->agentProfiles
                ->map(fn ($agent): array => [
                    'id' => $agent->id,
                    'slug' => $agent->slug,
                    'name' => $agent->display_name ?: $agent->user?->display_name ?: $agent->user?->name,
                    'designation' => $agent->designation,
                    'email' => $agent->professional_email ?: $agent->user?->email,
                    'phone' => $agent->professional_phone,
                    'status' => $agent->status,
                    'is_visible' => (bool) $agent->is_visible,
                ])->values()->all()),
            'floorplan' => $this->whenLoaded('media', function () use ($request): ?array {
                $floorplan = $this->media->firstWhere('media_type', 'floorplan');
                return $floorplan ? ['id' => $floorplan->id, 'url' => $this->normalizeMediaUrl($request, $floorplan->file_url, (string) $floorplan->id)] : null;
            }),
            'creator' => $this->whenLoaded('creator', function (): array {
                return [
                    'id' => $this->creator?->id,
                    'name' => $this->creator?->name,
                    'email' => $this->creator?->email,
                ];
            }),
            'timeline_events' => $this->whenLoaded('activityLogs', function (): array {
                return $this->activityLogs
                    ->map(function ($log): array {
                        $metadata = $log->metadata ?? [];

                        return [
                            'id' => $log->id,
                            'action' => $log->action,
                            'title' => $metadata['title'] ?? $log->action ?? 'Update',
                            'description' => $log->description,
                            'comment' => $metadata['comment'] ?? null,
                            'user_name' => $log->user_name,
                            'user_role' => $log->user_role,
                            'created_at' => $log->created_at?->toISOString(),
                        ];
                    })
                    ->values()
                    ->all();
            }),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
