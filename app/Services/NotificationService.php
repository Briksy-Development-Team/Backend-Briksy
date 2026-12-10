<?php

namespace App\Services;

use App\Models\User;
use App\Models\PropertyListing;
use App\Models\SeekerSavedSearch;
use App\Notifications\PlatformNotification;
use App\Services\Webhooks\WebhookDispatcherService;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class NotificationService
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly PlanCapabilityResolver $planCapabilities,
    )
    {
    }

    private const REQUIRED_PERMISSION_MAP = [
        'company_signup' => 'company.view',
        'organization_created' => 'company.view',
        'organization_updated' => 'company.view',
        'organization_deleted' => 'company.view',
        'property_created' => 'property.view',
        'property_submitted_for_review' => 'property.view',
        'builder_project_submitted_for_review' => 'property.view',
        'property_approved' => 'property.view',
        'property_rejected' => 'property.view',
        'property_published' => 'property.view',
        'property_location_verified' => 'property.view',
        'property_location_verification_removed' => 'property.view',
        'property_archived' => 'property.view',
        'property_republished' => 'property.view',
        'property_location_missing' => 'property.update',
        'admin_user_invited' => 'user.view',
        'user_invited' => 'user.view',
        'user_role_changed' => 'user.update',
        'order_created' => 'order.view',
        'payment_status_changed' => 'order.update',
        'payment_failed' => 'order.update',
        'plan_request_created' => 'plan_request.view',
        'plan_request_approved' => 'plan_request.view',
        'plan_request_rejected' => 'plan_request.view',
        'pricing_inquiry_created' => 'plan.view',
        'coupon_created' => 'coupon.view',
        'coupon_updated' => 'coupon.view',
        'coupon_activated' => 'coupon.view',
        'coupon_deactivated' => 'coupon.view',
        'service_created' => 'service.view',
        'service_updated' => 'service.view',
        'service_deleted' => 'service.view',
        'builder_enquiry_received' => 'project.view',
        'builder_enquiry_submitted' => null,
        'builder_enquiry_follow_up_due' => 'project.view',
        'setting_updated' => 'settings.view',
        'email_template_created' => 'email_template.view',
        'email_template_updated' => 'email_template.view',
        'email_template_deleted' => 'email_template.view',
    ];

    public function notifySuperAdmins(array $payload, ?string $mailSubject = null, ?string $mailCtaLabel = null): void
    {
        $users = User::query()
            ->whereHas('roles', fn (Builder $query) => $query->where('name', 'super_admin'))
            ->get();

        $this->notifyUsers($users, $payload, $mailSubject, $mailCtaLabel);
    }

    public function notifySuperAdminTeam(array $payload, ?string $mailSubject = null, ?string $mailCtaLabel = null): void
    {
        $users = User::query()
            ->whereHas('roles', fn (Builder $query) => $query->whereIn('name', ['super_admin', 'super_admin_employee']))
            ->get();

        $this->notifyUsers($users, $payload, $mailSubject, $mailCtaLabel);
    }

    public function notifyAdminsForOrganisation(string $organisationId, array $payload, ?string $mailSubject = null, ?string $mailCtaLabel = null): void
    {
        $users = User::query()
            ->where('organization_id', $organisationId)
            ->whereHas('roles', fn (Builder $query) => $query->whereIn('name', ['admin', 'admin_staff']))
            ->get();

        $this->notifyUsers($users, $payload, $mailSubject, $mailCtaLabel);
    }

    public function notifyUser(User $user, array $payload, ?string $mailSubject = null, ?string $mailCtaLabel = null): void
    {
        $this->notifyUsers(collect([$user]), $payload, $mailSubject, $mailCtaLabel);
    }

    public function notifySavedSearchMatches(PropertyListing $property): void
    {
        if ($property->status !== \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED) {
            return;
        }

        $property->loadMissing('propertyType');
        SeekerSavedSearch::query()->with('user')->chunkById(100, function ($searches) use ($property): void {
            foreach ($searches as $search) {
                if (!$search->user || !$this->savedSearchMatches($search, $property)) {
                    continue;
                }
                $payload = $this->buildPayload(
                    'new_property_alert',
                    'A new property matches your saved search',
                    sprintf('%s is now available.', $property->title),
                    PropertyListing::class,
                    $property->id,
                    '/property/' . $property->id,
                    'normal',
                    null,
                    $property->org_id,
                );
                $payload['dedupe_key'] = 'saved-search:' . $search->id . ':' . $property->id;
                $this->notifyUser($search->user, $payload, 'New property matching your saved search', 'View property');
            }
        });
    }

    private function savedSearchMatches(SeekerSavedSearch $search, PropertyListing $property): bool
    {
        $min = $property->pricing_type === 'estimated' ? $property->price_min : $property->price;
        $max = $property->pricing_type === 'estimated' ? $property->price_max : $property->price;
        if ($search->budget_min !== null && $max !== null && (float) $max < (float) $search->budget_min) return false;
        if ($search->budget_max !== null && $min !== null && (float) $min > (float) $search->budget_max) return false;

        $types = array_filter((array) $search->property_types_json);
        if ($types !== []) {
            $propertyTypeValues = [(string) $property->property_type_id, (string) $property->propertyType?->name, (string) $property->propertyType?->slug];
            if (array_intersect(array_map('strval', $types), $propertyTypeValues) === []) return false;
        }

        $locations = array_filter((array) $search->location_json);
        if ($locations !== []) {
            $haystack = strtolower(implode(' ', array_filter([$property->suburb, $property->state, $property->postcode, $property->address])));
            $locationMatch = collect($locations)->flatten()->filter()->contains(fn ($value): bool => str_contains($haystack, strtolower((string) $value)));
            if (!$locationMatch) return false;
        }
        return true;
    }

    /**
     * @param Collection<int, User> $users
     */
    private function notifyUsers(Collection $users, array $payload, ?string $mailSubject, ?string $mailCtaLabel): void
    {
        $payload['required_permission'] ??= $this->resolveRequiredPermission($payload['type'] ?? '');

        $users
            ->unique('id')
            ->each(function (User $user) use ($payload, $mailSubject, $mailCtaLabel): void {
                if (!$this->canReceiveNotification($user, $payload)) {
                    return;
                }

                if ($this->isDuplicate($user, $payload)) {
                    return;
                }

                try {
                    $user->notify(new PlatformNotification($payload, $mailSubject, $mailCtaLabel));
                    if ($user->organization) {
                        $this->webhookDispatcher->dispatch(
                            'notification.sent',
                            [
                                'notification_type' => $payload['type'] ?? null,
                                'title' => $payload['title'] ?? null,
                                'message' => $payload['message'] ?? null,
                                'recipient_user_id' => $user->id,
                                'recipient_email' => $user->email,
                                'required_permission' => $payload['required_permission'] ?? null,
                            ],
                            $user->organization,
                            $user,
                            sprintf('%s:%s', $payload['type'] ?? 'notification.sent', $user->id),
                            ['mail_subject' => $mailSubject, 'cta_label' => $mailCtaLabel]
                        );
                    }
                } catch (Throwable $throwable) {
                    Log::warning('Notification dispatch failed.', [
                        'user_id' => $user->id,
                        'notification_type' => $payload['type'] ?? null,
                        'error' => $throwable->getMessage(),
                    ]);
                }
            });
    }

    private function isDuplicate(User $user, array $payload): bool
    {
        $query = $user->notifications()
            ->where('type', PlatformNotification::class)
            ->where('data->type', $payload['type'] ?? null);

        if (isset($payload['dedupe_key'])) {
            $query->where('data->dedupe_key', $payload['dedupe_key']);
        } else {
            $query->where('data->entity_type', $payload['entity_type'] ?? null)
                ->where('data->entity_id', $payload['entity_id'] ?? null)
                ->where('data->action_url', $payload['action_url'] ?? null);
        }

        $notification = $query->latest()->first();

        return (bool) $notification && (isset($payload['dedupe_key']) || $notification->created_at?->diffInSeconds(now()) < 60);
    }

    public function buildPayload(
        string $type,
        string $title,
        string $message,
        ?string $entityType = null,
        ?string $entityId = null,
        ?string $actionUrl = null,
        string $priority = 'normal',
        ?string $actorId = null,
        ?string $organisationId = null,
        ?string $requiredPermission = null,
    ): array {
        return [
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action_url' => $actionUrl,
            'priority' => $priority,
            'actor_id' => $actorId,
            'organisation_id' => $organisationId,
            'required_permission' => $requiredPermission ?? $this->resolveRequiredPermission($type),
        ];
    }

    public function notificationPreferenceDefaults(): array
    {
        return [
            'in_app_enabled' => true,
            'email_enabled' => true,
            'type_preferences' => [],
        ];
    }

    public function resolveRequiredPermission(string $type): ?string
    {
        return self::REQUIRED_PERMISSION_MAP[$type] ?? null;
    }

    private function canReceiveNotification(User $user, array $payload): bool
    {
        // Superadmins are the platform reviewers and must receive review
        // notifications even if a permission seed/update is incomplete.
        if ($user->isSuperAdmin()) {
            return true;
        }

        $requiredPermission = $payload['required_permission'] ?? null;

        $category = $this->planCapabilities->category($user);
        if ($category === 'trades-professionals' && is_string($requiredPermission) && str_starts_with($requiredPermission, 'property.')) {
            return false;
        }
        if (($this->planCapabilities->isAgent($user) || $category === 'builders') && is_string($requiredPermission) && str_starts_with($requiredPermission, 'service.')) {
            return false;
        }

        if (!$requiredPermission) {
            return true;
        }

        return $user->hasPermission($requiredPermission);
    }
}
