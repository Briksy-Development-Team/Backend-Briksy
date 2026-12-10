<?php

namespace App\Services;

use App\Models\AgentAnalyticsEvent;
use App\Models\AgentProfile;
use Illuminate\Http\Request;

class AgentAnalyticsService
{
    public const EVENTS = ['profile_view', 'contact_click', 'phone_reveal', 'email_click', 'website_click', 'share'];

    public function record(AgentProfile $profile, Request $request, string $event, array $metadata = []): void
    {
        AgentAnalyticsEvent::create(['agent_profile_id' => $profile->id, 'organization_id' => $profile->organization_id, 'user_id' => $request->user()?->id, 'anonymous_id' => $request->header('X-Anonymous-Id'), 'event_type' => $event, 'traffic_source' => $request->input('traffic_source'), 'device_type' => $request->input('device_type'), 'metadata' => $metadata, 'occurred_at' => now()]);
    }

    public function summary(AgentProfile $profile, ?string $from = null, ?string $to = null): array
    {
        $query = $profile->analyticsEvents()->when($from, fn ($q) => $q->where('occurred_at', '>=', $from))->when($to, fn ($q) => $q->where('occurred_at', '<=', $to));
        return ['total_events' => (clone $query)->count(), 'by_event' => (clone $query)->selectRaw('event_type, COUNT(*) as total')->groupBy('event_type')->pluck('total', 'event_type')];
    }
}
