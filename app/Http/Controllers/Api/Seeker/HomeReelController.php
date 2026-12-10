<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Models\BuilderProject;
use App\Models\MarketingReel;
use App\Models\Organization;
use App\Models\PropertyListing;
use App\Models\Service;
use Illuminate\Http\Request;

class HomeReelController extends Controller
{
    public function __invoke(Request $request)
    {
        $reels = MarketingReel::query()
            ->with([
                'organization.currentSubscription.addons.addon',
                'model',
            ])
            ->whereHas('organization.currentSubscription.addons.addon', function ($query): void {
                $query->where(function ($query): void {
                    $query->whereRaw('LOWER(feature_key) IN (?, ?)', ['briksy_exclusive', 'briksy-exclusive'])
                        ->orWhereRaw('LOWER(slug) IN (?, ?)', ['briksy_exclusive', 'briksy-exclusive']);
                });
            })
            ->latest()
            ->get()
            ->filter(fn (MarketingReel $reel): bool => $this->isPublic($reel->model) && $this->hasActiveExclusive($reel->organization))
            ->take(max(1, min((int) $request->integer('limit', 12), 24)));

        return $this->success([
            'items' => $reels->map(fn (MarketingReel $reel): array => $this->item($request, $reel))->values()->all(),
        ], 'Homepage reels retrieved successfully.');
    }

    private function isPublic(mixed $model): bool
    {
        if ($model instanceof PropertyListing) {
            return in_array($model->status, ['Published', 'Approved'], true);
        }

        if ($model instanceof BuilderProject) {
            return in_array($model->status, ['published', 'approved', 'Published', 'Approved'], true);
        }

        if ($model instanceof Service) {
            return (bool) $model->is_active;
        }

        return $model instanceof Organization;
    }

    private function hasActiveExclusive(?Organization $organization): bool
    {
        return (bool) $organization?->currentSubscription?->addons
            ?->filter(fn ($subscriptionAddon): bool => $subscriptionAddon->isCurrentlyActive())
            ->contains(fn ($subscriptionAddon): bool => in_array(
                strtolower(trim((string) ($subscriptionAddon->addon?->feature_key ?? ''))),
                ['briksy_exclusive', 'briksy-exclusive'],
                true,
            ) || in_array(
                strtolower(trim((string) ($subscriptionAddon->addon?->slug ?? ''))),
                ['briksy_exclusive', 'briksy-exclusive'],
                true,
            ));
    }

    private function item(Request $request, MarketingReel $reel): array
    {
        $model = $reel->model;
        $organization = $reel->organization;
        $title = $model instanceof PropertyListing
            ? $model->title
            : ($model instanceof Service ? ($model->title ?: $model->name) : ($model instanceof BuilderProject ? $model->name : $organization?->name));

        return [
            'id' => $reel->id,
            'title' => $title ?: 'Briksy Exclusive',
            'description' => $model?->description,
            'video_url' => rtrim($request->getSchemeAndHttpHost(), '/') . '/api/marketing-reels/' . $reel->id,
            'image' => $reel->thumbnail_url
                ? rtrim($request->getSchemeAndHttpHost(), '/') . '/api/marketing-reels/' . $reel->id . '/thumbnail'
                : $this->imageUrl($request, $model, $organization),
            'uploader' => [
                'name' => $organization?->name ?: 'Briksy Exclusive',
                'avatar' => $this->organizationMediaUrl($request, $organization?->logo_url, $organization?->id, 'profile'),
                'is_verified' => (bool) ($organization?->is_verified ?? false),
            ],
            'label' => 'Briksy Exclusive',
        ];
    }

    private function imageUrl(Request $request, mixed $model, ?Organization $organization): ?string
    {
        $media = $model?->relationLoaded('media') ? $model->media->firstWhere('media_type', 'image') : null;
        if ($media) {
            $prefix = $model instanceof Service ? 'service-media' : 'media';
            return $this->storedMediaUrl($request, $media->file_url, $media->id, $prefix);
        }

        return $this->organizationMediaUrl($request, $organization?->banner_url, $organization?->id, 'banner')
            ?: $this->organizationMediaUrl($request, $organization?->logo_url, $organization?->id, 'profile');
    }

    private function storedMediaUrl(Request $request, ?string $url, string $id, string $prefix): ?string
    {
        if (!$url) {
            return null;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        return rtrim($request->getSchemeAndHttpHost(), '/') . '/api/' . $prefix . '/' . $id;
    }

    private function organizationMediaUrl(Request $request, ?string $url, ?string $id, string $type): ?string
    {
        if (!$url || !$id) {
            return null;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '/')) {
            return rtrim($request->getSchemeAndHttpHost(), '/') . $url;
        }
        return rtrim($request->getSchemeAndHttpHost(), '/') . '/api/organization-media/' . $id . '/' . $type;
    }
}
