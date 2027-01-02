<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\AgentProfileResource;
use App\Models\AgentProfile;
use App\Models\AgentProfileEvent;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentProfileController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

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

    /** Takes a profile off the website. Only a super admin can reinstate it. */
    public function revoke(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        abort_if($agentProfile->isRevoked(), 422, 'This profile is already revoked.');

        $from = $agentProfile->status;
        $agentProfile->update(['status' => 'suspended', 'is_visible' => false]);
        $this->recordAndNotify($request, $agentProfile, 'revoked', $from, $data['reason'] ?? null);

        return $this->success($this->resource($agentProfile), 'Agent profile revoked.');
    }

    public function reinstate(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        abort_unless($agentProfile->isRevoked(), 422, 'This profile is not revoked.');

        $from = $agentProfile->status;
        $agentProfile->publishOrDraft();
        $this->recordAndNotify($request, $agentProfile, 'reinstated', $from);

        return $this->success($this->resource($agentProfile), 'Agent profile reinstated.');
    }

    private function resource(AgentProfile $agentProfile): AgentProfileResource
    {
        return new AgentProfileResource($agentProfile->fresh()->load(['user', 'organization', 'agentType', 'media']));
    }

    private function recordAndNotify(Request $request, AgentProfile $profile, string $action, ?string $from, ?string $reason = null): void
    {
        AgentProfileEvent::create(['agent_profile_id' => $profile->id, 'user_id' => $request->user()->id, 'event_type' => $action, 'from_status' => $from, 'to_status' => $profile->status, 'reason' => $reason]);

        $name = $profile->display_name ?: $profile->user?->name ?: 'An agent';
        $message = match (true) {
            $action === 'revoked' => sprintf('The agent profile for %s was removed from the Briksy website.%s', $name, $reason ? ' Reason: '.$reason : ''),
            $profile->status === 'published' => sprintf('The agent profile for %s is live on the Briksy website again.', $name),
            default => sprintf('The agent profile for %s was reinstated. Complete the required fields to publish it.', $name),
        };
        $title = 'Agent profile '.$action;
        $payload = $this->notifications->buildPayload('agent_profile_'.$action, $title, $message, AgentProfile::class, $profile->id, '/admin/agent-profiles', 'high', $request->user()->id, $profile->organization_id);

        $this->notifications->notifyAdminsForOrganisation($profile->organization_id, ['required_permission' => 'user.view'] + $payload, $title, 'View agent profiles');
        if ($profile->user) {
            // The agent hears about their own profile even without staff-management access.
            $this->notifications->notifyUser($profile->user, $payload, $title, 'View agent profiles');
        }
    }
}
