<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\AgentProfileResource;
use App\Models\AgentProfile;
use App\Models\AgentProfileEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentProfileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AgentProfile::query()->with(['user', 'organization', 'agentType', 'media'])->withCount('properties')->latest();
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        elseif (!$request->boolean('include_archived')) $query->where('status', '!=', 'archived');
        if ($request->filled('organization_id')) $query->where('organization_id', $request->string('organization_id')->toString());
        if ($request->filled('agent_type_id')) $query->where('agent_type_id', $request->string('agent_type_id')->toString());
        if ($request->filled('search')) $query->where(function ($searchQuery) use ($request): void { $term = '%'.$request->string('search')->toString().'%'; $searchQuery->where('display_name', 'like', $term)->orWhere('designation', 'like', $term)->orWhereHas('organization', fn ($organizationQuery) => $organizationQuery->where('name', 'like', $term)); });
        $profiles = $query->paginate(min(max((int) $request->input('per_page', 20), 1), 100));
        return $this->paginated(AgentProfileResource::collection($profiles), $profiles, 'Agent profiles retrieved successfully.');
    }

    public function review(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'published', 'rejected', 'suspended', 'unpublished'])], 'reason' => ['nullable', 'string', 'max:2000']]);
        $from = $agentProfile->status;
        $to = $data['status'];
        $agentProfile->update(['status' => $to, 'is_visible' => $to === 'published', 'published_at' => $to === 'published' ? ($agentProfile->published_at ?? now()) : $agentProfile->published_at]);
        AgentProfileEvent::create(['agent_profile_id' => $agentProfile->id, 'user_id' => $request->user()->id, 'event_type' => 'reviewed', 'from_status' => $from, 'to_status' => $to, 'reason' => $data['reason'] ?? null]);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'organization', 'agentType'])), 'Agent profile status updated.');
    }

    public function archive(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $from = $agentProfile->status;
        $agentProfile->update(['status' => 'archived', 'is_visible' => false]);
        AgentProfileEvent::create(['agent_profile_id' => $agentProfile->id, 'user_id' => $request->user()->id, 'event_type' => 'archived', 'from_status' => $from, 'to_status' => 'archived']);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'organization', 'agentType'])), 'Agent profile archived successfully.');
    }

    public function restore(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $from = $agentProfile->status;
        $agentProfile->update(['status' => 'approved', 'is_visible' => false]);
        AgentProfileEvent::create(['agent_profile_id' => $agentProfile->id, 'user_id' => $request->user()->id, 'event_type' => 'restored', 'from_status' => $from, 'to_status' => 'approved']);
        return $this->success(new AgentProfileResource($agentProfile->fresh()->load(['user', 'organization', 'agentType'])), 'Agent profile restored successfully.');
    }
}
