<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\SuperAdmin\SubscriptionPlanResource;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        $organization = $user->organization()->with(['plan', 'currentSubscription'])->first();
        abort_unless($organization, 403, 'Subscription management is available to admin organizations only.');

        $plans = SubscriptionPlan::query()
            ->visibleTo($organization)
            ->orderByDesc('popular')
            ->orderBy('ranking_priority')
            ->orderBy('price')
            ->get();

        return $this->success([
            'plans' => SubscriptionPlanResource::collection($plans)->resolve(),
            'subscription' => $user->subscriptionSummary(),
        ], 'Subscription plans retrieved successfully.');
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        return $this->success([
            'subscription' => $user->subscriptionSummary(),
        ], 'Subscription status retrieved successfully.');
    }
}
