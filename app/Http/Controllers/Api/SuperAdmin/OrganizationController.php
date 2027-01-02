<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\SuperAdmin\OrganizationIndexRequest;
use App\Http\Requests\Api\SuperAdmin\OrganizationStoreRequest;
use App\Http\Requests\Api\SuperAdmin\OrganizationUpdateRequest;
use App\Http\Resources\SuperAdmin\OrganizationResource;
use App\Models\Organization;
use App\Services\Billing\StripeInvoiceHistoryService;
use App\Services\NotificationService;
use App\Services\DynamicIdGeneratorService;
use App\Services\ReferralService;
use App\Support\Properties\PropertyWorkflow;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;

class OrganizationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly DynamicIdGeneratorService $idGenerator,
        private readonly ReferralService $referralService
    )
    {
    }

    public function index(OrganizationIndexRequest $request): JsonResponse
    {
        $query = Organization::query()
            ->with(['organizationType', 'plan', 'offices'])
            ->withCount([
                'users as staff_count' => fn ($userQuery) => $userQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->whereIn('name', ['admin', 'admin_staff'])),
                'propertyListings as pending_properties_count' => fn ($propertyQuery) => $propertyQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
                'builderProjects as pending_builder_projects_count' => fn ($projectQuery) => $projectQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
            ]);

        // Organization onboarding stores the admin's email on the users table,
        // not in organizations.contact_email in every flow. Include linked
        // users in the global organization search so a newly onboarded account
        // can be found by the email used during signup.
        if ($request->filled('search')) {
            $search = $request->search();
            $query->where(function ($searchQuery) use ($request, $search): void {
                foreach ($request->searchableColumns() as $index => $column) {
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $searchQuery->{$method}($column, 'like', "%{$search}%");
                }

                $searchQuery->orWhereHas('users', function ($userQuery) use ($search): void {
                    $userQuery
                        ->where('email', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
            });
        }
        ApiQueryBuilder::applyFilters($query, $request->filters(), $request->allowedFilters());

        $typeSlugs = collect(explode(',', $request->string('filter.type_slug')->toString()))
            ->map(fn (string $value) => trim($value))
            ->filter()
            ->values();
        $typeSlug = $typeSlugs->first() ?? '';
        $planFamilyFilter = $request->string('filter.plan_family')->toString();
        $isAbnVerifiedCategory = in_array($typeSlug, ['trades-professionals', 'builders', 'buyers-agent'], true)
            || in_array($planFamilyFilter, ['property_owner', 'buyers_agent'], true);

        if ($typeSlugs->isNotEmpty()) {
            $query->whereHas('organizationType', fn ($typeQuery) => $typeQuery->whereIn('slug', $typeSlugs->all()));
        }

        if ($request->filled('filter.plan_family')) {
            // Businesses that started checkout but have not paid have no plan
            // yet. List them under the plan they were buying, or their type.
            $query->where(function ($familyQuery) use ($planFamilyFilter): void {
                $familyQuery
                    ->whereHas('plan', fn ($planQuery) => $planQuery->where('plan_family', $planFamilyFilter))
                    ->orWhere(fn ($unpaidQuery) => $unpaidQuery
                        ->whereNull('plan_id')
                        ->where(fn ($matchQuery) => $matchQuery
                            ->whereHas('subscriptions.plan', fn ($planQuery) => $planQuery->where('plan_family', $planFamilyFilter))
                            ->orWhereHas('organizationType', fn ($typeQuery) => $typeQuery
                                ->where('plan_family', $planFamilyFilter)
                                ->when($planFamilyFilter === 'property_owner', fn ($q) => $q->orWhereIn('slug', ['real-estate', 'property-management'])))));
            });
        }

        if ($request->boolean('filter.active_subscription')) {
            $query->whereHas('currentSubscription', function ($subscriptionQuery): void {
                $subscriptionQuery
                    ->whereIn('status', ['active', 'trialing'])
                    ->where(function ($periodQuery): void {
                        $periodQuery->whereNull('current_period_start')->orWhere('current_period_start', '<=', now());
                    })
                    ->where(function ($periodQuery): void {
                        $periodQuery->whereNull('current_period_end')->orWhere('current_period_end', '>=', now());
                    });
            });
        }

        if ($request->filled('filter.service_slug')) {
            $serviceSlug = $request->string('filter.service_slug')->toString();
            $query->whereHas('services', fn ($serviceQuery) => $serviceQuery->where('services.slug', $serviceSlug));
        }

        if ($request->filled('filter.service_group_slug')) {
            $serviceGroupSlug = $request->string('filter.service_group_slug')->toString();
            $query->whereHas('serviceGroups', fn ($serviceGroupQuery) => $serviceGroupQuery->where('service_groups.slug', $serviceGroupSlug));
        }

        if ($request->filled('filter.addon_feature')) {
            $addonFeature = $request->string('filter.addon_feature')->toString();
            $addonSlug = str_replace('_', '-', $addonFeature);

            $query->whereHas('currentSubscription', function ($subscriptionQuery) use ($addonFeature, $addonSlug): void {
                $subscriptionQuery->whereHas('addons.addon', function ($addonQuery) use ($addonFeature, $addonSlug): void {
                    $addonQuery->where(function ($featureQuery) use ($addonFeature, $addonSlug): void {
                        $featureQuery
                            ->whereIn('feature_key', [$addonFeature, $addonSlug])
                            ->orWhereIn('slug', [$addonFeature, $addonSlug]);
                    });
                });
            });
        }

        if ($request->filled('filter.business_type')) {
            $businessTypes = collect(explode(',', $request->string('filter.business_type')->toString()))
                ->map(fn (string $value) => trim($value))
                ->filter()
                ->values();

            $allowedBusinessTypes = ['organisation', 'company', 'solo_trader'];
            $invalidBusinessTypes = $businessTypes->diff($allowedBusinessTypes)->values();

            if ($invalidBusinessTypes->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'filter.business_type' => ['The selected filter.business_type is invalid.'],
                ]);
            }

            if ($businessTypes->isNotEmpty()) {
                $query->whereIn('business_type', $businessTypes->all());
            }
        }

        if ($request->filled('filter.business_verification_status')) {
            $verificationStatus = $request->string('filter.business_verification_status')->toString();
            if ($isAbnVerifiedCategory) {
                $query->where('abn_verified', $verificationStatus === 'verified');
            } else {
                $query->where('business_verification_status', $verificationStatus);
            }
        }

        if ($request->filled('filter.review_status')) {
            $reviewStatus = $request->string('filter.review_status')->toString();
            $query->where(function ($reviewQuery) use ($reviewStatus): void {
                if (in_array($reviewStatus, ['pending_properties', 'pending_any'], true)) {
                    $reviewQuery->whereHas('propertyListings', fn ($propertyQuery) => $propertyQuery
                        ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW));
                }

                if ($reviewStatus === 'pending_any') {
                    $reviewQuery->orWhereHas('builderProjects', fn ($projectQuery) => $projectQuery
                        ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW));
                } elseif ($reviewStatus === 'pending_projects') {
                    $reviewQuery->whereHas('builderProjects', fn ($projectQuery) => $projectQuery
                        ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW));
                }
            });
        }

        ApiQueryBuilder::applyDateRangeFilter($query, 'created_at', $request->input('filter.created_at'));

        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at', stablePagination: true);

        $paginator = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            OrganizationResource::collection($paginator),
            $paginator,
            'Organizations retrieved successfully.'
        );
    }

    public function show(Organization $organization): JsonResponse
    {
        $organization->load([
            'organizationType',
            'plan',
            'offices',
            'currentSubscription.plan',
            'currentSubscription.addons.addon',
            'orders.plan',
            'orders.invoice',
            'inquiries' => fn ($query) => $query->latest()->limit(5),
            'inquiries.organization',
            'activityLogs',
        ])
            ->loadCount([
                'users as staff_count' => fn ($userQuery) => $userQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->whereIn('name', ['admin', 'admin_staff'])),
                'propertyListings as property_count',
                'propertyListings as pending_properties_count' => fn ($propertyQuery) => $propertyQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
                'builderProjects as builder_project_count',
                'builderProjects as pending_builder_projects_count' => fn ($projectQuery) => $projectQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
                'ownedServices as service_count',
                'inquiries as enquiries_count',
            ]);

        return $this->success(
            new OrganizationResource($organization),
            'Organization retrieved successfully.'
        );
    }

    public function invoices(Organization $organization, StripeInvoiceHistoryService $invoiceHistory): JsonResponse
    {
        $customerId = $invoiceHistory->customerId($organization);
        $stripeKey = config('services.stripe.secret');
        if (!$customerId || !$stripeKey) {
            return $this->success(['invoices' => []], 'Invoice history retrieved successfully.');
        }

        try {
            return $this->success([
                'invoices' => $invoiceHistory->list(new StripeClient($stripeKey), $organization, $customerId),
            ], 'Invoice history retrieved successfully.');
        } catch (\Throwable $exception) {
            Log::warning('Unable to retrieve invoice history.', [
                'organization_id' => $organization->id,
                'customer_id' => $customerId,
                'message' => $exception->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => 'Unable to retrieve invoice history.'], 502);
        }
    }

    public function store(OrganizationStoreRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['abn'] = preg_replace('/\s+/', '', (string) ($validated['abn'] ?? ''));
        $validated['business_verification_status'] = $validated['business_verification_status'] ?? 'pending';
        $validated['generated_id'] = $this->idGenerator->generate('organizations');
        $validated['referral_code'] = $validated['referral_code'] ?? $this->referralService->generateCode();
        $offices = $validated['offices'] ?? [];
        unset($validated['offices']);
        $organization = Organization::query()->create($validated);
        $this->syncOffices($organization, $offices);
        $organization->load(['organizationType', 'plan', 'offices'])
            ->loadCount([
                'propertyListings as pending_properties_count' => fn ($propertyQuery) => $propertyQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
            ]);

        $this->notificationService->notifySuperAdmins(
            $this->notificationService->buildPayload(
                'company_created',
                'New company signup',
                sprintf('Company "%s" has been created.', $organization->name),
                Organization::class,
                $organization->id,
                "/super-admin/companies/{$organization->id}",
                'high',
                $request->user()?->id,
                $organization->id
            ),
            'New company signup',
            'Review company'
        );

        return $this->created(
            new OrganizationResource($organization),
            'Organization created successfully.'
        );
    }

    public function update(OrganizationUpdateRequest $request, Organization $organization): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('type_id', $validated) || array_key_exists('plan_id', $validated)) {
            $organization->loadMissing(['organizationType', 'plan']);
            $type = array_key_exists('type_id', $validated)
                ? \App\Models\OrganizationType::query()->find($validated['type_id'])
                : $organization->organizationType;
            $plan = array_key_exists('plan_id', $validated)
                ? (isset($validated['plan_id']) ? \App\Models\SubscriptionPlan::query()->find($validated['plan_id']) : null)
                : $organization->plan;

            if ($type?->plan_family && $plan && $type->plan_family !== $plan->plan_family) {
                return response()->json(['success' => false, 'message' => 'The selected plan is not available for this organization type.'], 422);
            }
        }

        if (array_key_exists('abn', $validated)) {
            $validated['abn'] = preg_replace('/\s+/', '', (string) $validated['abn']);
        }

        $offices = array_key_exists('offices', $validated) ? $validated['offices'] : null;
        unset($validated['offices']);
        $organization->fill($validated);
        $organization->save();
        if ($offices !== null) {
            $this->syncOffices($organization, $offices);
        }
        $organization->load(['organizationType', 'plan', 'offices'])
            ->loadCount([
                'propertyListings as pending_properties_count' => fn ($propertyQuery) => $propertyQuery
                    ->where('status', PropertyWorkflow::STATUS_PENDING_REVIEW),
            ]);

        return $this->success(
            new OrganizationResource($organization),
            'Organization updated successfully.'
        );
    }

    private function syncOffices(Organization $organization, array $offices): void
    {
        $keptIds = [];

        foreach ($offices as $office) {
            $officeModel = !empty($office['id'])
                ? $organization->offices()->whereKey($office['id'])->first()
                : null;
            $officeModel ??= $organization->offices()->make();
            $officeModel->fill(Arr::except($office, ['id']));
            $organization->offices()->save($officeModel);
            $keptIds[] = $officeModel->id;
        }

        $query = $organization->offices();
        if ($keptIds) {
            $query->whereNotIn('id', $keptIds);
        }
        $query->delete();
    }

    public function destroy(Organization $organization): JsonResponse
    {
        $organization->delete();

        return $this->success([], 'Organization deactivated successfully.');
    }

    public function restore(string $organization): JsonResponse
    {
        $organizationModel = Organization::withTrashed()->findOrFail($organization);
        $organizationModel->restore();

        return $this->success(
            new OrganizationResource($organizationModel->fresh()->load(['organizationType', 'plan'])),
            'Organization activated successfully.'
        );
    }

    public function assignPlan(Request $request, Organization $organization): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['nullable', 'uuid', 'exists:subscription_plans,id'],
        ]);

        if ($validated['plan_id'] ?? null) {
            $organization->loadMissing('organizationType');
            $planFamily = $organization->organizationType?->plan_family;
            $plan = \App\Models\SubscriptionPlan::query()->findOrFail($validated['plan_id']);
            if ($planFamily && $plan->plan_family !== $planFamily) {
                return response()->json(['success' => false, 'message' => 'The selected plan is not available for this organization type.'], 422);
            }
        }

        $organization->update([
            'plan_id' => $validated['plan_id'] ?? null,
        ]);

        $organization->load(['organizationType', 'plan']);

        $this->notificationService->notifyAdminsForOrganisation(
            $organization->id,
            $this->notificationService->buildPayload(
                'plan_changed',
                'Plan updated',
                sprintf('Your company plan has been updated for "%s".', $organization->name),
                Organization::class,
                $organization->id,
                "/admin/settings",
                'normal',
                $request->user()?->id,
                $organization->id
            ),
            'Plan updated',
            'Open settings'
        );

        return $this->success(
            new OrganizationResource($organization),
            'Plan assigned successfully.'
        );
    }

    public function approveVerification(Organization $organization): JsonResponse
    {
        $organization->update([
            'business_verification_status' => 'verified',
            'is_verified' => true,
        ]);

        $organization->load(['organizationType', 'plan']);

        $this->notificationService->notifyAdminsForOrganisation(
            $organization->id,
            $this->notificationService->buildPayload(
                'abn_verified',
                'ABN verification completed',
                sprintf('Your organisation "%s" has been verified.', $organization->name),
                Organization::class,
                $organization->id,
                "/admin/settings",
                'high',
                request()->user()?->id,
                $organization->id
            ),
            'ABN verified',
            'View company'
        );

        return $this->success(
            new OrganizationResource($organization),
            'Business verification approved successfully.'
        );
    }

    public function rejectVerification(Organization $organization): JsonResponse
    {
        $organization->update([
            'business_verification_status' => 'rejected',
            'is_verified' => false,
        ]);

        $organization->load(['organizationType', 'plan']);

        $this->notificationService->notifyAdminsForOrganisation(
            $organization->id,
            $this->notificationService->buildPayload(
                'abn_rejected',
                'ABN verification failed',
                sprintf('Your organisation "%s" verification was rejected.', $organization->name),
                Organization::class,
                $organization->id,
                "/admin/settings",
                'high',
                request()->user()?->id,
                $organization->id
            ),
            'ABN verification rejected',
            'View company'
        );

        return $this->success(
            new OrganizationResource($organization),
            'Business verification rejected successfully.'
        );
    }
}
