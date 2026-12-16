<?php

namespace App\Http\Resources\SuperAdmin;

use App\Http\Resources\MarketingReelResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class ServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'display_id' => $this->display_id,
            'name' => $this->serviceCategory?->name ?: $this->name,
            'title' => $this->serviceCategory?->name ?: $this->title,
            'category' => $this->serviceCategory?->name ?: $this->category,
            'service_category_id' => $this->service_category_id,
            'service_category' => $this->whenLoaded('serviceCategory', fn (): ?array => $this->serviceCategory ? [
                'id' => $this->serviceCategory->id,
                'name' => $this->serviceCategory->name,
                'label' => $this->serviceCategory->name,
                'slug' => $this->serviceCategory->slug,
                'is_active' => (bool) $this->serviceCategory->is_active,
            ] : null),
            'slug' => $this->slug,
            'description' => $this->description,
            'service_area' => $this->service_area,
            'service_area_geometry' => $this->service_area_geometry,
            'rate_from' => $this->rate_from !== null ? (float) $this->rate_from : null,
            'rate_to' => $this->rate_to !== null ? (float) $this->rate_to : null,
            'is_active' => (bool) $this->is_active,
            'organization_id' => $this->organization_id,
            'organization_type' => $this->whenLoaded('organizationType', fn (): ?array => $this->organizationType ? [
                'id' => $this->organizationType->id,
                'name' => $this->organizationType->name,
                'slug' => $this->organizationType->slug,
            ] : null),
            'organization' => $this->whenLoaded('organization', fn (): ?array => $this->organization ? [
                'id' => $this->organization->id,
                'name' => $this->organization->name,
                'business_type' => $this->organization->business_type,
            ] : null),
            'organization_count' => $this->organizations_count ?? null,
            'service_group_count' => $this->service_groups_count ?? null,
            'images' => $this->whenLoaded('media', fn (): array => $this->media
                ->where('media_type', 'image')->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $this->mediaUrl($request, $media->file_url, $media->id),
                    'is_primary' => (bool) $media->is_primary,
                    'sort_order' => (int) $media->sort_order,
                ])->values()->all()),
            'videos' => $this->whenLoaded('media', fn (): array => $this->media
                ->where('media_type', 'video')->map(fn ($media): array => [
                    'id' => $media->id,
                    'url' => $this->mediaUrl($request, $media->file_url, $media->id),
                    'is_primary' => (bool) $media->is_primary,
                    'sort_order' => (int) $media->sort_order,
                ])->values()->all()),
            'shorts' => $this->whenLoaded('marketingReels', fn (): array => MarketingReelResource::collection($this->marketingReels)->resolve()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'timeline_events' => $this->whenLoaded('activityLogs', fn (): array => $this->activityLogs->map(fn ($log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'title' => str($log->action ?: 'Activity')->replace('_', ' ')->title()->toString(),
                'description' => $log->description,
                'created_at' => $log->created_at?->toISOString(),
            ])->values()->all()),
        ];
    }

    private function mediaUrl(Request $request, string $url, string $id): string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return URL::temporarySignedRoute(
            'service-media.show',
            now()->addHours(24),
            [
                'serviceMedia' => $id,
                'context' => 'admin',
            ],
        );
    }
}
