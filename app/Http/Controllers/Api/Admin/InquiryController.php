<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\Admin\AdminInquiryResource;
use App\Models\Inquiry;
use App\Models\InquiryNote;
use App\Support\Query\ApiQueryBuilder;
use App\Services\NotificationService;
use App\Support\Business\BusinessModuleResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InquiryController extends Controller
{
    public function __construct(private readonly BusinessModuleResolver $moduleResolver) {}

    public function index(Request $request): JsonResponse
    {
        $query = Inquiry::query()
            ->with(['propertyListing.organization.organizationType', 'propertyListing.features.group', 'propertyListing.propertyType', 'organization.organizationType', 'plan', 'agentProfile', 'notes.user']);

        $this->scopeToAdminOrganization($query, $request);
        if ($request->boolean('pricing_only') || str_contains($request->path(), 'pricing-inquiries')) {
            $query->where('lead_source', 'pricing');
        }
        $this->applySearch($query, (string) $request->query('search', ''));
        $this->applyFilters($query, $request);

        $sort = (string) $request->query('sort', 'created_at');
        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = [
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
            'status' => 'status',
            'subject' => 'subject',
            'display_id' => 'reference_no',
            'reference_no' => 'reference_no',
        ];

        $query->orderBy($allowedSorts[$sort] ?? 'created_at', $direction);
        if ($this->isSuperAdminRoute($request)) {
            $query->orderBy('id');
        }

        $inquiries = $query
            ->paginate(ApiQueryBuilder::normalizePerPage((int) $request->query('per_page', 10)))
            ->withQueryString();

        return $this->paginated(
            AdminInquiryResource::collection($inquiries),
            $inquiries,
            'Inquiries retrieved successfully.'
        );
    }

    public function show(Request $request, Inquiry $inquiry): JsonResponse
    {
        $inquiry->load(['propertyListing.organization.organizationType', 'propertyListing.features.group', 'propertyListing.propertyType', 'organization.organizationType', 'plan', 'agentProfile', 'notes.user']);

        abort_unless($this->canAccessInquiry($request, $inquiry), 403);

        return $this->success(
            new AdminInquiryResource($inquiry),
            'Inquiry retrieved successfully.'
        );
    }

    public function updateStatus(Request $request, Inquiry $inquiry): JsonResponse
    {
        abort_unless($this->isSuperAdminRoute($request), 403);
        $data = $request->validate(['status' => ['required', 'in:new,contacted,in_discussion,checkout_sent,payment_pending,paid,closed,expired']]);
        $previousStatus = $inquiry->status;
        $inquiry->update(['status' => $data['status']]);
        if ($inquiry->user && $previousStatus !== $inquiry->status) {
            $notifications = app(NotificationService::class);
            $notifications->notifyUser(
                $inquiry->user,
                $notifications->buildPayload(
                    'inquiry_activity',
                    'Your enquiry was updated',
                    sprintf('The status of “%s” changed to %s.', $inquiry->subject, str_replace('_', ' ', $inquiry->status)),
                    Inquiry::class,
                    $inquiry->id,
                    '/profile/enquiries',
                    'normal',
                    $request->user()?->id,
                    $inquiry->organization_id,
                ),
                'Your Briksy enquiry was updated',
                'View enquiry'
            );
        }
        $inquiry->refresh()->load([
            'propertyListing.organization.organizationType',
            'propertyListing.features.group',
            'propertyListing.propertyType',
            'organization.organizationType',
            'plan',
            'agentProfile',
            'notes.user',
        ]);

        return $this->success(new AdminInquiryResource($inquiry), 'Inquiry status updated successfully.');
    }

    public function storeNote(Request $request, Inquiry $inquiry): JsonResponse
    {
        abort_unless($this->canAccessInquiry($request, $inquiry), 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);
        $note = InquiryNote::query()->create([
            'inquiry_id' => $inquiry->id,
            'user_id' => $request->user()?->id,
            'body' => trim($data['body']),
        ]);

        $note->load('user');
        return $this->created([
            'id' => $note->id,
            'body' => $note->body,
            'created_at' => $note->created_at?->toISOString(),
            'user' => $note->user?->name ?? $note->user?->email,
        ], 'Enquiry note added successfully.');
    }

    private function scopeToAdminOrganization(Builder $query, Request $request): void
    {
        if ($this->isSuperAdminRoute($request)) {
            return;
        }

        $organizationId = $request->user()?->organization_id;
        abort_unless($organizationId, 403);

        $query->where('organization_id', $organizationId);
        if ($request->user()?->hasRole('admin_staff')) {
            $query->where(function (Builder $staffQuery) use ($request): void {
                $staffQuery->where('staff_id', $request->user()->id)->orWhereHas('agentProfile', fn (Builder $profileQuery) => $profileQuery->where('user_id', $request->user()->id));
            });
        }
        $allowedSources = $this->allowedLeadSources($request);
        if ($allowedSources !== null) {
            $query->whereIn('lead_source', $allowedSources);
        }
    }

    private function canAccessInquiry(Request $request, Inquiry $inquiry): bool
    {
        if ($this->isSuperAdminRoute($request)) {
            return true;
        }

        if ((string) $inquiry->organization_id !== (string) $request->user()?->organization_id) return false;
        return !$request->user()?->hasRole('admin_staff') || $inquiry->staff_id === $request->user()->id || $inquiry->agentProfile?->user_id === $request->user()->id;
    }

    private function isSuperAdminRoute(Request $request): bool
    {
        return str_starts_with($request->path(), 'api/super-admin/');
    }

    /** @return array<string>|null */
    private function allowedLeadSources(Request $request): ?array
    {
        if ($this->isSuperAdminRoute($request)) {
            return null;
        }

        return match ($this->moduleResolver->category($request->user())) {
            'real-estate' => ['property_listing', 'auction_registration'],
            'trades-professionals' => ['service_profile'],
            'buyers-agent', 'real-estate-agent' => ['agent_profile'],
            'builders' => ['builder_profile', 'property_listing', 'auction_registration'],
            default => [],
        };
    }

    private function applySearch(Builder $query, string $search): void
    {
        if (blank($search)) {
            return;
        }

        $query->where(function (Builder $builder) use ($search): void {
            $builder
                ->where('reference_no', 'like', "%{$search}%")
                ->orWhere('subject', 'like', "%{$search}%")
                ->orWhere('message', 'like', "%{$search}%")
                ->orWhere('seeker_name', 'like', "%{$search}%")
                ->orWhere('seeker_email', 'like', "%{$search}%")
                ->orWhereHas('propertyListing', fn (Builder $property): Builder => $property->where('title', 'like', "%{$search}%"))
                ->orWhereHas('organization', fn (Builder $organization): Builder => $organization->where('name', 'like', "%{$search}%"));
        });
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $filters = (array) $request->query('filter', []);

        if (!empty($filters['status'])) {
            $statuses = array_filter(explode(',', (string) $filters['status']));
            $query->whereIn('status', $statuses);
        }

        if (!empty($filters['is_urgent'])) {
            $query->where('is_urgent', filter_var($filters['is_urgent'], FILTER_VALIDATE_BOOLEAN));
        }

        if (!empty($filters['lead_source'])) {
            $query->where('lead_source', $filters['lead_source']);
        }

        if ($this->isSuperAdminRoute($request) && !empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        // Detail pages must never use the global super-admin listing as a
        // substitute for the selected parent's related records.
        if ($this->isSuperAdminRoute($request) && !empty($filters['organization_id'])) {
            $query->where('organization_id', (string) $filters['organization_id']);
        }

        if (!empty($filters['property_listing_id'])) {
            $query->where('property_listing_id', $filters['property_listing_id']);
        }
    }
}
