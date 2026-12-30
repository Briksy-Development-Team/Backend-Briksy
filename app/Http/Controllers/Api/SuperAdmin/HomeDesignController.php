<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Models\HomeDesign;
use App\Models\HomeDesignApprovalEvent;
use App\Support\Properties\PropertyWorkflow;
use Illuminate\Http\Request;

class HomeDesignController extends Controller
{
    public function index(Request $request)
    {
        $query = HomeDesign::query()->with('organization')->withCount('variants')->latest();
        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(fn ($builder) => $builder->where('name', 'like', "%{$search}%")->orWhere('reference', 'like', "%{$search}%"));
        }
        if ($request->filled('filter.status')) $query->where('status', $request->string('filter.status')->toString());
        else $query->where('status', '!=', PropertyWorkflow::STATUS_ARCHIVED);
        $organizationId = $request->input('organization_id') ?? $request->input('filter.organization_id');
        if ($organizationId) $query->where('organization_id', $organizationId);
        $items = $query->paginate(max(1, min($request->integer('per_page', 20), 100)))->withQueryString();
        return $this->paginated($items, $items, 'Home designs retrieved successfully.');
    }

    public function show(HomeDesign $homeDesign) { return $this->success($homeDesign->load(['organization', 'variants', 'facades', 'interiorOptions', 'approvalEvents.user', 'media']), 'Home design retrieved successfully.'); }

    public function approve(Request $request, HomeDesign $homeDesign)
    {
        $fromStatus = $homeDesign->status;
        $homeDesign->forceFill(['status' => PropertyWorkflow::STATUS_PUBLISHED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'published_at' => now(), 'rejection_reason' => null])->save();
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'approved', $fromStatus, $homeDesign->status);
        return $this->success($homeDesign, 'Home design approved and published successfully.');
    }

    public function reject(Request $request, HomeDesign $homeDesign)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $fromStatus = $homeDesign->status;
        $homeDesign->forceFill(['status' => PropertyWorkflow::STATUS_REJECTED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'published_at' => null, 'rejection_reason' => $data['rejection_reason']])->save();
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'rejected', $fromStatus, $homeDesign->status, $data['rejection_reason']);
        return $this->success($homeDesign, 'Home design rejected successfully.');
    }

    public function archive(Request $request, HomeDesign $homeDesign)
    {
        $fromStatus = $homeDesign->status;
        $homeDesign->update([
            'archived_from_status' => $fromStatus === 'archived' ? $homeDesign->archived_from_status : $fromStatus,
            'status' => 'archived',
            'published_at' => null,
        ]);
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'archived', $fromStatus, $homeDesign->status);
        return $this->success([], 'Home design archived successfully.');
    }

    public function restore(Request $request, HomeDesign $homeDesign)
    {
        $fromStatus = $homeDesign->status;
        // Super Admin restoration must not silently publish or bypass the
        // builder's approval workflow. The builder can submit it again.
        $homeDesign->update([
            'status' => $homeDesign->archived_from_status && $homeDesign->archived_from_status !== PropertyWorkflow::STATUS_PUBLISHED
                ? $homeDesign->archived_from_status
                : 'draft',
            'archived_from_status' => null,
            'published_at' => null,
        ]);
        $this->recordApprovalEvent($homeDesign, $request->user()->id, 'restored', $fromStatus, $homeDesign->status);
        return $this->success([], 'Home design restored to the private workflow.');
    }

    private function recordApprovalEvent(HomeDesign $design, string $userId, string $action, ?string $fromStatus, ?string $toStatus, ?string $reason = null): void
    {
        HomeDesignApprovalEvent::create(['home_design_id' => $design->id, 'user_id' => $userId, 'action' => $action, 'from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason]);
    }
}
