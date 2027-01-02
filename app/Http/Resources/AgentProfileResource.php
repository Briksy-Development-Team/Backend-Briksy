<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AgentProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $public = $this->status === 'published' && $this->is_visible;
        $adminRequest = $request->is('admin/*') || $request->is('api/admin/*')
            || $request->is('super-admin/*') || $request->is('api/super-admin/*');
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'user_id' => $this->when($adminRequest, $this->user_id),
            'display_name' => $this->display_name ?: $this->user?->display_name ?: $this->user?->name,
            'designation' => $this->designation,
            'tagline' => $this->tagline,
            'short_introduction' => $this->short_introduction,
            'biography' => $this->when($adminRequest || !$public || $request->routeIs('seeker.agent.*'), $this->biography),
            'years_experience' => $this->years_experience,
            'experience_years' => $this->experience_total_months !== null ? intdiv((int) $this->experience_total_months, 12) : $this->years_experience,
            'experience_months' => $this->experience_total_months !== null ? ((int) $this->experience_total_months % 12) : null,
            'experience_total_months' => $this->experience_total_months,
            'licence_number' => $this->licence_number,
            'licence_state' => $this->licence_state,
            'qualifications' => $this->qualifications ?? [],
            'specialisations' => $this->specialisations ?? [],
            'service_areas' => $this->service_areas ?? [],
            'languages' => $this->languages ?? [],
            'professional_email' => $this->professional_email,
            'professional_phone' => $this->professional_phone,
            'google_reviews_url' => $this->google_reviews_url,
            'social_links' => $this->social_links ?? [],
            'photo_url' => $this->photo_url ?: $this->mediaUrl($request, $this->media?->firstWhere('media_type', 'agent_photo')),
            'cover_image_url' => $this->cover_image_url ?: $this->mediaUrl($request, $this->media?->firstWhere('media_type', 'agent_cover')),
            'media' => $this->whenLoaded('media', fn (): array => $this->media->map(fn ($media): array => [
                'id' => $media->id, 'type' => $media->media_type, 'url' => $this->mediaUrl($request, $media),
            ])->values()->all()),
            'status' => $this->status,
            'is_visible' => (bool) $this->is_visible,
            'agent_type' => $this->whenLoaded('agentType', fn (): ?array => $this->agentType ? [
                'id' => $this->agentType->id, 'slug' => $this->agentType->slug,
                'name' => $this->agentType->name, 'label' => $this->agentType->label,
            ] : null),
            'organization' => $this->whenLoaded('organization', fn (): ?array => $this->organization ? [
                'id' => $this->organization->id, 'name' => $this->organization->name,
                'slug' => $this->organization->slug, 'logo_url' => $this->organization->logo_url,
            ] : null),
            'user' => $this->when($adminRequest && $this->relationLoaded('user'), fn (): ?array => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'display_name' => $this->user->display_name,
                'email' => $this->user->email,
            ] : null),
            'assigned_property_count' => $this->whenCounted('properties'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function mediaUrl(Request $request, $media): ?string
    {
        if (!$media?->file_url) return null;
        if ($request->is('api/admin/*', 'api/super-admin/*')) return $media->previewUrl();
        return rtrim($request->getSchemeAndHttpHost(), '/').'/api/media/'.$media->id;
    }
}
