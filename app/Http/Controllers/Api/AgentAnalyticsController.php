<?php

namespace App\Http\Controllers\Api;

use App\Models\AgentProfile;
use App\Services\AgentAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentAnalyticsController extends Controller
{
    public function __construct(private readonly AgentAnalyticsService $analytics) {}

    public function track(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        abort_unless($agentProfile->status === 'published' && $agentProfile->is_visible, 404);
        $data = $request->validate(['event_type' => ['required', Rule::in(AgentAnalyticsService::EVENTS)], 'metadata' => ['nullable', 'array'], 'traffic_source' => ['nullable', 'string', 'max:80'], 'device_type' => ['nullable', 'string', 'max:40']]);
        $this->analytics->record($agentProfile, $request, $data['event_type'], $data['metadata'] ?? []);
        return $this->success([], 'Analytics event recorded.');
    }

    public function admin(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        abort_unless((string) $request->user()?->organization_id === (string) $agentProfile->organization_id, 403);
        return $this->success($this->analytics->summary($agentProfile, $request->input('from'), $request->input('to')), 'Agent analytics retrieved successfully.');
    }
}
