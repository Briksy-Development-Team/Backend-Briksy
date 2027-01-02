<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

class PublicMediaEntitlementService
{
    public const VIDEO_LENGTH = 'Video Length (seconds)';

    public const REEL_LENGTH = 'Reel Length (seconds)';

    /**
     * Resolve the public media limit for an organisation.
     *
     * A null limit is the existing feature convention for unlimited. An
     * organisation without a current subscription has no public media
     * entitlement; uploaded media is not deleted.
     */
    public function limitFor(?Organization $organization, string $entity, string $mediaType): int|null
    {
        if (! $organization) {
            return 0;
        }

        $subscription = $organization->relationLoaded('currentSubscription')
            ? $organization->getRelation('currentSubscription')
            : $organization->currentSubscription()->with('plan')->first();

        if ($subscription && !$subscription->relationLoaded('plan')) {
            $subscription->load('plan');
        }

        if (!$subscription || !in_array($subscription->status, ['active', 'trialing'], true)) {
            return 0;
        }

        if (($subscription->current_period_start && $subscription->current_period_start->isFuture()) || ($subscription->current_period_end && $subscription->current_period_end->isPast())) {
            $subscription = null;
        }

        $plan = $subscription?->plan;
        if (! $plan) {
            return 0;
        }

        $featureNames = $this->featureNames($entity, $mediaType);
        // Use the last matching row so legacy duplicate feature entries honor
        // the value currently edited in the plan UI.
        $feature = collect($plan->features ?? [])->reverse()->first(function (mixed $feature) use ($featureNames): bool {
            return in_array($this->normalise($feature['name'] ?? ''), $featureNames, true);
        });

        $addonKey = $mediaType === 'video' ? 'videos' : ($mediaType === 'image' ? 'images' : null);
        $addonCapacity = $addonKey ? (int) $subscription->addons
            ->loadMissing('addon')
            ->filter(fn ($subscriptionAddon): bool => $subscriptionAddon->isCurrentlyActive())
            ->sum(fn ($subscriptionAddon): int => max(0, (int) $subscriptionAddon->quantity) * max(0, (int) data_get($subscriptionAddon->addon?->limits, $addonKey, 0))) : 0;

        if (! is_array($feature)) {
            // Existing property plans pre-date media entitlements. Keep their
            // current public behaviour until explicit media features exist.
            return $addonCapacity > 0 ? $addonCapacity : null;
        }

        if (! ($feature['enabled'] ?? false)) {
            return 0;
        }

        if (array_key_exists('value', $feature) && $feature['value'] === null) {
            return $addonCapacity > 0 ? $addonCapacity : null;
        }

        return max(0, (int) ($feature['value'] ?? 0)) + $addonCapacity;
    }

    public function take(Collection $media, ?int $limit): Collection
    {
        $media = $media->sortBy([
            ['is_primary', 'desc'],
            ['sort_order', 'asc'],
            ['created_at', 'asc'],
        ]);

        if ($limit === null) {
            return $media->values();
        }

        return $media->take($limit)->values();
    }

    /**
     * Reject an upload before a file is written to storage. Existing media is
     * deliberately counted but never removed, including after a downgrade.
     */
    public function assertUploadAllowed(
        ?Organization $organization,
        string $entity,
        string $mediaType,
        int $existingCount,
        int $newCount,
    ): void {
        if ($newCount <= 0) {
            return;
        }

        $limit = $this->limitFor($organization, $entity, $mediaType);
        if ($limit === null) {
            return;
        }

        if ($mediaType === 'video' && $limit === 0) {
            $this->uploadError(
                'PLAN_VIDEO_NOT_INCLUDED',
                'Video uploads are not included in your current plan.'
            );
        }

        if ($mediaType === 'document' && $limit === 0) {
            $this->uploadError(
                'PLAN_DOCUMENT_NOT_INCLUDED',
                'Document uploads are not included in your current plan.'
            );
        }

        if ($existingCount + $newCount > $limit) {
            $label = $mediaType === 'video' ? 'videos' : ($mediaType === 'document' ? 'documents' : 'images');
            $this->uploadError(
                $mediaType === 'video' ? 'PLAN_VIDEO_LIMIT_REACHED' : ($mediaType === 'document' ? 'PLAN_DOCUMENT_LIMIT_REACHED' : 'PLAN_IMAGE_LIMIT_REACHED'),
                sprintf('You have reached the maximum number of %s allowed by your current plan.', $label)
            );
        }
    }

    /**
     * Reject videos that run longer than the plan allows, before anything is
     * stored. The seconds are an ordinary plan feature, so super admins can
     * change them. Plans without the feature have no length limit.
     */
    public function assertVideoLength(?Organization $organization, array $files, string $feature = self::VIDEO_LENGTH): void
    {
        $files = array_filter($files, static fn (mixed $file): bool => $file instanceof UploadedFile);
        if ($files === []) {
            return;
        }

        $subscription = $organization?->currentSubscription()->with('plan')->first();
        $row = collect($subscription?->plan?->features ?? [])->first(
            fn (array $item): bool => $this->normalise((string) ($item['name'] ?? '')) === $this->normalise($feature)
        );
        $limit = ($row['enabled'] ?? false) ? (int) ($row['value'] ?? 0) : 0;
        if ($limit <= 0) {
            return;
        }

        foreach ($files as $file) {
            $seconds = $this->videoSeconds($file);
            if ($seconds === null) {
                $this->uploadError(
                    'VIDEO_LENGTH_UNREADABLE',
                    sprintf('We could not read the length of "%s". Please upload it as an MP4 or MOV file.', $file->getClientOriginalName())
                );
            }

            // Exported clips often run a fraction of a second over.
            if ($seconds >= $limit + 1) {
                $this->uploadError(
                    'PLAN_VIDEO_TOO_LONG',
                    sprintf('"%s" is %d seconds long. Your current plan allows up to %d seconds.', $file->getClientOriginalName(), (int) round($seconds), $limit)
                );
            }
        }
    }

    private function videoSeconds(UploadedFile $file): ?float
    {
        try {
            $seconds = (float) ((new \getID3())->analyze($file->getRealPath())['playtime_seconds'] ?? 0);
        } catch (\Throwable) {
            return null;
        }

        return $seconds > 0 ? $seconds : null;
    }

    private function uploadError(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => $code,
            'message' => $message,
        ], 422));
    }

    private function featureNames(string $entity, string $mediaType): array
    {
        $entity = $this->normalise($entity);
        $mediaType = $this->normalise($mediaType);

        $names = [
            "{$entity} {$mediaType}",
            "{$entity} {$mediaType}s",
            "{$entity} media {$mediaType}",
            "{$entity} media {$mediaType}s",
        ];

        if ($entity === 'service' && $mediaType === 'image') {
            $names[] = 'portfolio photos';
            $names[] = 'portfolio images';
        }

        if ($entity === 'service' && $mediaType === 'video') {
            $names[] = 'portfolio videos';
        }

        if ($entity === 'project') {
            $names[] = "project {$mediaType}s";
        }

        if ($entity === 'home_design') {
            $names[] = "home design {$mediaType}s";
        }

        if (in_array($mediaType, ['reel', 'short', 'shorts', 'reels'], true)) {
            $names[] = 'reels';
            $names[] = 'marketing content';
            $names[] = 'marketing content (shorts/reels)';
        }

        // Subscription plans may expose these limits using the platform-wide
        // labels shown in the plan catalogue.
        $names[] = $mediaType === 'image' ? 'images limit' : ($mediaType === 'video' ? 'videos limit' : 'reels');
        $names[] = $mediaType === 'image' ? 'images' : ($mediaType === 'video' ? 'videos' : 'reels');

        return array_values(array_unique(array_map(fn (string $name): string => $this->normalise($name), $names)));
    }

    private function normalise(string $value): string
    {
        return strtolower(trim(preg_replace('/\\s+/', ' ', $value) ?? ''));
    }
}
