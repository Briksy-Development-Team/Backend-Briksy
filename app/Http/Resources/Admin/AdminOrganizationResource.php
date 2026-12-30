<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\MarketingReelResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOrganizationResource extends JsonResource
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

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'display_id' => $this->generated_id ?: $this->id,
            'image' => $this->mediaUrl($request, $this->logo_url, 'profile') ?: '/media/avatars/blank.png',
            'logo_url' => $this->mediaUrl($request, $this->logo_url, 'profile'),
            'banner_url' => $this->mediaUrl($request, $this->banner_url, 'banner'),
            'name' => $this->name,
            'referral_code' => $this->referral_code,
            'trading_name' => $this->trading_name,
            'email' => $this->contact_email,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'status' => $this->deleted_at === null ? 'Active' : 'Blocked',
            'abn' => $this->abn,
            'acn' => $this->acn,
            'entity_name' => $this->entity_name,
            'entity_type' => $this->entity_type,
            'entity_status' => $this->entity_status,
            'abn_verified' => (bool) $this->abn_verified,
            'abn_verified_at' => $this->abn_verified_at?->toISOString(),
            'gst_registered' => (bool) $this->gst_registered,
            'abn_effective_from' => $this->abn_effective_from?->toDateString(),
            'business_type' => $this->business_type,
            'business_verification_status' => $this->business_verification_status,
            'is_verified' => (bool) $this->is_verified,
            'address' => $this->address,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'offices' => $this->whenLoaded('offices', fn (): array => $this->offices->map(fn ($office): array => [
                'id' => $office->id,
                'name' => $office->name,
                'address' => $office->address,
                'state' => $office->state,
                'postcode' => $office->postcode,
                'latitude' => $office->latitude,
                'longitude' => $office->longitude,
                'contact_phone' => $office->contact_phone,
                'contact_email' => $office->contact_email,
            ])->values()->all()),
            'description' => $this->description,
            'website' => $this->website,
            'google_reviews_url' => $this->google_reviews_url,
            'social_links' => $this->social_links ?? [],
            'service_areas' => $this->service_areas ?? [],
            'service_category_id' => $this->service_category_id,
            'service_category' => $this->whenLoaded('serviceCategory', fn (): ?array => $this->serviceCategory ? [
                'id' => $this->serviceCategory->id,
                'name' => $this->serviceCategory->name,
                'label' => $this->serviceCategory->label,
                'slug' => $this->serviceCategory->slug,
                'is_active' => (bool) ($this->serviceCategory->is_active ?? true),
            ] : null),
            'opening_hours' => $this->opening_hours,
            'intro_video_url' => $this->intro_video_url,
            'reel_urls' => $this->reel_urls ?? [],
            'shorts' => $this->whenLoaded('marketingReels', fn (): array => MarketingReelResource::collection($this->marketingReels)->resolve()),
            'licensed_staff_seats' => $this->licensed_staff_seats,
            'staff_count' => (int) ($this->staff_count ?? 0),
            'created_at' => $this->created_at?->toISOString(),
            'member_since' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'type' => $this->whenLoaded('organizationType', fn (): ?array => $this->organizationType ? [
                'id' => $this->organizationType->id,
                'name' => $this->organizationType->name,
                'label' => $this->organizationType->label,
                'slug' => $this->organizationType->slug,
                'module' => $this->organizationType->module,
                'capability_profile' => $this->organizationType->capability_profile,
                'is_active' => (bool) ($this->organizationType->is_active ?? true),
            ] : null),
        ];
    }
}
