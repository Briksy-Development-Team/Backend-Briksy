<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\AgentProfileResource;
use App\Models\AgentProfile;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentProfileController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AgentProfile::query()->publiclyVisible()->with(['organization', 'agentType'])->withCount('properties');
        ApiQueryBuilder::applySearch($query, $request->string('search')->toString(), ['display_name', 'designation', 'tagline']);
        if ($request->filled('organization_id')) $query->where('organization_id', $request->string('organization_id')->toString());
        if ($request->filled('agent_type')) {
            $query->whereHas('agentType', fn ($typeQuery) => $typeQuery->where('slug', $request->string('agent_type')->toString()));
        }
        if ($request->filled('specialisation')) $query->whereJsonContains('specialisations', $request->string('specialisation')->toString());
        $profiles = $query->orderBy('display_name')->paginate(ApiQueryBuilder::normalizePerPage($request->integer('per_page'), 20, 100));
        return $this->paginated(AgentProfileResource::collection($profiles), $profiles, 'Public agent profiles retrieved successfully.');
    }

    public function show(AgentProfile $agentProfile): JsonResponse
    {
        abort_unless($agentProfile->status === 'published' && $agentProfile->is_visible, 404);
        return $this->success(new AgentProfileResource($agentProfile->load(['organization', 'agentType'])->loadCount('properties')), 'Agent profile retrieved successfully.');
    }
}
