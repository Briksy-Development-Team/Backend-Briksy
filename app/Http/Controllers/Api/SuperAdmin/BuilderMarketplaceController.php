<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderEnquiry;
use App\Models\BuilderHouseLandPackage;
use App\Models\BuilderProfile;
use App\Models\BuilderProfileApprovalEvent;
use App\Models\BuilderEnquiryEvent;
use App\Models\BuilderEnquiryCommunication;
use App\Models\BuilderCatalogueApprovalEvent;
use App\Models\User;
use Illuminate\Http\Request;

class BuilderMarketplaceController extends Controller
{
    public function profiles(Request $request)
    {
        $query = BuilderProfile::query()->with(['organization', 'media', 'approvalEvents.user'])->latest();
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->whereHas('organization', fn ($builder) => $builder->where('name', 'like', "%{$term}%"));
        }
        $items = $query->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated($items, $items, 'Builder profiles retrieved successfully.');
    }

    public function displayHomes(Request $request)
    {
        $items = $this->filtered($request, BuilderDisplayHome::query()->with(['organization', 'homeDesign', 'approvalEvents.user']));
        return $this->paginated($items, $items, 'Display homes retrieved successfully.');
    }

    public function showDisplayHome(BuilderDisplayHome $displayHome)
    {
        return $this->success($displayHome->load(['organization', 'homeDesign', 'variant', 'media', 'approvalEvents.user']), 'Display home retrieved successfully.');
    }

    public function approveProfile(Request $request, BuilderProfile $builderProfile)
    {
        $fromStatus = $builderProfile->verification_status;
        $builderProfile->update(['verification_status' => 'verified', 'is_published' => true]);
        BuilderProfileApprovalEvent::create(['builder_profile_id' => $builderProfile->id, 'user_id' => $request->user()->id, 'action' => 'approved', 'from_status' => $fromStatus, 'to_status' => 'verified']);
        return $this->success($builderProfile, 'Builder profile approved and published successfully.');
    }

    public function rejectProfile(Request $request, BuilderProfile $builderProfile)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $fromStatus = $builderProfile->verification_status;
        $builderProfile->update(['verification_status' => 'rejected', 'is_published' => false]);
        BuilderProfileApprovalEvent::create(['builder_profile_id' => $builderProfile->id, 'user_id' => $request->user()->id, 'action' => 'rejected', 'from_status' => $fromStatus, 'to_status' => 'rejected', 'reason' => $data['rejection_reason']]);
        return $this->success(['profile' => $builderProfile, 'rejection_reason' => $data['rejection_reason']], 'Builder profile rejected successfully.');
    }

    public function packages(Request $request)
    {
        $items = $this->filtered($request, BuilderHouseLandPackage::query()->with(['organization', 'homeDesign', 'approvalEvents.user']));
        return $this->paginated($items, $items, 'House and land packages retrieved successfully.');
    }

    public function showPackage(BuilderHouseLandPackage $package)
    {
        return $this->success($package->load(['organization', 'homeDesign', 'variant', 'landPropertyListing', 'media', 'approvalEvents.user']), 'House and land package retrieved successfully.');
    }

    public function enquiries(Request $request)
    {
        $items = $this->filtered($request, BuilderEnquiry::query()->with(['organization', 'homeDesign', 'displayHome', 'houseLandPackage', 'assignedTo', 'events.user', 'communications.user']));
        return $this->paginated($items, $items, 'Builder enquiries retrieved successfully.');
    }

    public function exportEnquiries(Request $request)
    {
        $query = BuilderEnquiry::query()
            ->with(['organization', 'homeDesign', 'displayHome', 'houseLandPackage'])
            ->tap(fn ($builder) => $this->applyEnquiryFilters($builder, $request))
            ->latest();
        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['created_at', 'organisation', 'name', 'email', 'mobile_number', 'enquiry_type', 'is_urgent', 'status', 'home_design', 'display_home', 'house_land_package', 'land_status', 'budget', 'timeline', 'message']);
            foreach ($query->cursor() as $enquiry) {
                fputcsv($output, [$enquiry->created_at, $enquiry->organization?->name, $enquiry->name, $enquiry->email, $enquiry->mobile_number, $enquiry->enquiry_type, $enquiry->is_urgent ? 'yes' : 'no', $enquiry->status, $enquiry->homeDesign?->name, $enquiry->displayHome?->name, $enquiry->houseLandPackage?->name, $enquiry->land_status, $enquiry->budget, $enquiry->timeline, $enquiry->message]);
            }
            fclose($output);
        }, 'builder-enquiries-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function approveDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'published']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'approved', $fromStatus, $displayHome->status);
        return $this->success($displayHome, 'Display home approved and published successfully.');
    }

    public function rejectDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'rejected']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'rejected', $fromStatus, $displayHome->status, $data['rejection_reason']);
        return $this->success($displayHome, 'Display home rejected successfully.');
    }

    public function approvePackage(Request $request, BuilderHouseLandPackage $package)
    {
        $fromStatus = $package->status;
        $package->update(['status' => 'published']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'approved', $fromStatus, $package->status);
        return $this->success($package, 'House and land package approved and published successfully.');
    }

    public function rejectPackage(Request $request, BuilderHouseLandPackage $package)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $fromStatus = $package->status;
        $package->update(['status' => 'rejected']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'rejected', $fromStatus, $package->status, $data['rejection_reason']);
        return $this->success($package, 'House and land package rejected successfully.');
    }

    public function archiveDisplayHome(Request $request, BuilderDisplayHome $displayHome)
    {
        $fromStatus = $displayHome->status;
        $displayHome->update(['status' => 'archived']);
        $this->recordCatalogueEvent($displayHome, $request->user()->id, 'archived', $fromStatus, $displayHome->status);
        return $this->success([], 'Display home archived successfully.');
    }

    public function archivePackage(Request $request, BuilderHouseLandPackage $package)
    {
        $fromStatus = $package->status;
        $package->update(['status' => 'archived']);
        $this->recordCatalogueEvent($package, $request->user()->id, 'archived', $fromStatus, $package->status);
        return $this->success([], 'House and land package archived successfully.');
    }

    public function updateEnquiry(Request $request, BuilderEnquiry $enquiry)
    {
        $data = $request->validate([
            'status' => ['required', 'in:new,contacted,consultation_scheduled,quotation_in_progress,quotation_provided,qualified,converted,closed,lost'],
            'internal_notes' => ['nullable', 'string', 'max:20000'],
            'assigned_to' => ['nullable', 'uuid', 'exists:users,id'],
            'follow_up_at' => ['nullable', 'date'],
        ]);
        $oldStatus = $enquiry->status;
        if (!empty($data['assigned_to'])) {
            abort_unless(User::query()->whereKey($data['assigned_to'])->exists(), 422, 'The selected staff member does not exist.');
        }
        if ($data['status'] === 'contacted' && !$enquiry->contacted_at) $data['contacted_at'] = now();
        if ($data['status'] === 'closed') $data['closed_at'] = now();
        $enquiry->update($data);
        if ($oldStatus !== $enquiry->status || array_key_exists('internal_notes', $data) || array_key_exists('assigned_to', $data) || array_key_exists('follow_up_at', $data)) {
            BuilderEnquiryEvent::create(['builder_enquiry_id' => $enquiry->id, 'user_id' => $request->user()->id, 'event_type' => $oldStatus !== $enquiry->status ? 'status_changed' : 'workflow_updated', 'from_status' => $oldStatus, 'to_status' => $enquiry->status, 'note' => $data['internal_notes'] ?? null, 'metadata' => ['assigned_to' => $enquiry->assigned_to, 'follow_up_at' => $enquiry->follow_up_at?->toIso8601String()]]);
        }
        return $this->success($enquiry->fresh(['organization', 'homeDesign', 'displayHome', 'houseLandPackage', 'assignedTo', 'events.user', 'communications.user']), 'Builder enquiry updated successfully.');
    }

    public function storeCommunication(Request $request, BuilderEnquiry $enquiry)
    {
        $data = $request->validate([
            'channel' => ['required', 'in:email,phone,sms,meeting,note'],
            'direction' => ['required', 'in:inbound,outbound,internal'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $communication = BuilderEnquiryCommunication::create([
            ...$data,
            'builder_enquiry_id' => $enquiry->id,
            'user_id' => $request->user()->id,
            'occurred_at' => $data['occurred_at'] ?? now(),
        ]);
        BuilderEnquiryEvent::create([
            'builder_enquiry_id' => $enquiry->id,
            'user_id' => $request->user()->id,
            'event_type' => 'communication_logged',
            'note' => $communication->body,
            'metadata' => ['channel' => $communication->channel, 'direction' => $communication->direction],
        ]);
        return $this->created($communication->load('user'), 'Enquiry communication logged successfully.');
    }

    private function filtered(Request $request, $query)
    {
        $organizationId = $request->input('organization_id') ?? $request->input('filter.organization_id');
        if ($organizationId) $query->where('organization_id', $organizationId);
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(function ($builder) use ($term): void {
                $builder->where('name', 'like', "%{$term}%")
                    ->orWhereHas('organization', fn ($organization) => $organization->where('name', 'like', "%{$term}%"));
            });
        }
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        return $query->latest()->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
    }

    private function applyEnquiryFilters($query, Request $request): void
    {
        $organizationId = $request->input('organization_id') ?? $request->input('filter.organization_id');
        if ($organizationId) $query->where('organization_id', $organizationId);
        if ($request->boolean('urgent')) $query->where('is_urgent', true);
        if ($request->filled('status')) $query->whereIn('status', array_filter(explode(',', $request->string('status')->toString()), fn ($value) => in_array($value, ['new', 'contacted', 'consultation_scheduled', 'quotation_in_progress', 'quotation_provided', 'qualified', 'converted', 'closed', 'lost'], true)));
        if ($request->filled('enquiry_type')) $query->where('enquiry_type', $request->string('enquiry_type')->toString());
        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(function ($builder) use ($term): void {
                $builder->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")->orWhere('mobile_number', 'like', "%{$term}%")->orWhereHas('organization', fn ($organization) => $organization->where('name', 'like', "%{$term}%"));
            });
        }
    }

    private function recordCatalogueEvent(object $catalogue, string $userId, string $action, ?string $fromStatus, ?string $toStatus, ?string $reason = null): void
    {
        BuilderCatalogueApprovalEvent::create(['catalogue_type' => $catalogue::class, 'catalogue_id' => $catalogue->id, 'user_id' => $userId, 'action' => $action, 'from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason]);
    }
}
