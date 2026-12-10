<?php

namespace App\Http\Controllers\Api;

use App\Models\PropertyListing;
use App\Services\PropertyAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PropertyAnalyticsController extends Controller
{
    public function __construct(private readonly PropertyAnalyticsService $analytics) {}

    public function track(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        $validated = $request->validate([
            'event_type' => ['required', 'string', Rule::in(PropertyAnalyticsService::EVENTS)],
            'metadata' => ['nullable', 'array'],
            'traffic_source' => ['nullable', 'string', 'max:80'],
            'device_type' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'string', 'max:40'],
        ]);
        $this->analytics->record($propertyListing, $request, $validated['event_type'], $validated['metadata'] ?? []);
        return $this->success([], 'Analytics event recorded.');
    }

    public function admin(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        abort_unless((string) $request->user()?->organization_id === (string) $propertyListing->org_id, 403);
        return $this->success($this->analytics->summary($propertyListing, $request->input('from'), $request->input('to')), 'Property analytics retrieved successfully.');
    }

    public function superAdmin(Request $request, PropertyListing $propertyListing): JsonResponse
    {
        return $this->success($this->analytics->summary($propertyListing, $request->input('from'), $request->input('to')), 'Property analytics retrieved successfully.');
    }
}
