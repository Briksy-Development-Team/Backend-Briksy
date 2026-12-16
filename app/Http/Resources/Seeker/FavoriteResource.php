<?php

namespace App\Http\Resources\Seeker;

use App\Models\Organization;
use App\Models\PropertyListing;
use App\Models\Service;
use App\Models\HomeDesign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\PublicVisibilityService;

class FavoriteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $favoritable = $this->favoritable;

        if (!$favoritable || !app(PublicVisibilityService::class)->target($favoritable)) {
            return [
                'id' => $this->id,
                'type' => null,
                'target' => null,
                'created_at' => $this->created_at?->toISOString(),
            ];
        }

        if ($favoritable instanceof PropertyListing) {
            $favoritable->loadMissing(['organization.organizationType', 'propertyType', 'media', 'features.group']);
        }

        if ($favoritable instanceof Organization) {
            $favoritable->loadMissing('organizationType');
        }

        if ($favoritable instanceof Service) {
            $favoritable->loadMissing(['organization', 'media']);
        }

        return [
            'id' => $this->id,
            'type' => $favoritable instanceof PropertyListing ? 'property' : ($favoritable instanceof Organization ? 'organization' : ($favoritable instanceof Service ? 'service' : ($favoritable instanceof HomeDesign ? 'home_design' : null))),
            'target' => $favoritable instanceof PropertyListing
                ? PropertyListingResource::make($favoritable)->resolve($request)
                : ($favoritable instanceof Organization
                    ? OrganizationResource::make($favoritable)->resolve($request)
                    : ($favoritable instanceof Service ? ServiceResource::make($favoritable)->resolve($request) : ($favoritable instanceof HomeDesign ? [
                        'id' => $favoritable->id,
                        'name' => $favoritable->name,
                        'slug' => $favoritable->slug,
                        'reference' => $favoritable->reference,
                        'organization_id' => $favoritable->organization_id,
                        'status' => $favoritable->status,
                    ] : null))),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
