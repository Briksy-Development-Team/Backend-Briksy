<?php

namespace App\Services;

use App\Models\PropertyAnalyticsEvent;
use App\Models\PropertyListing;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PropertyAnalyticsService
{
    public const EVENTS = [
        'property_impression', 'property_view', 'property_save', 'property_unsave',
        'property_share', 'property_phone_reveal', 'property_call_click', 'property_email_click',
        'property_sms_click', 'property_whatsapp_click', 'property_gallery_open',
        'property_photo_view', 'property_floorplan_view', 'property_video_play',
        'property_reel_view', 'property_virtual_tour_open', 'property_map_expand',
        'property_nearby_amenities_view', 'property_directions_click', 'property_brochure_download',
        'property_document_download', 'property_inspection_view', 'property_inspection_registered',
        'property_inspection_cancelled', 'property_agent_profile_click', 'property_organisation_profile_click',
    ];

    public function record(PropertyListing $property, Request $request, string $eventType, array $metadata = []): void
    {
        if (!Schema::hasTable('property_analytics_events') || !in_array($eventType, self::EVENTS, true)) {
            return;
        }

        $anonymousId = substr((string) ($request->header('X-Briksy-Visitor') ?: $request->cookie('briksy_visitor')), 0, 128);
        $sessionId = substr((string) $request->header('X-Briksy-Session'), 0, 128);
        $idempotencyKey = substr((string) $request->header('Idempotency-Key'), 0, 160);

        if ($idempotencyKey !== '') {
            $exists = PropertyAnalyticsEvent::query()
                ->where('property_listing_id', $property->id)
                ->where('idempotency_key', $idempotencyKey)
                ->exists();
            if ($exists) return;
        }

        PropertyAnalyticsEvent::query()->create([
            'property_listing_id' => $property->id,
            'organization_id' => $property->org_id,
            'user_id' => $request->user('sanctum')?->id,
            'anonymous_id' => $anonymousId !== '' ? hash('sha256', $anonymousId) : null,
            'session_id' => $sessionId !== '' ? hash('sha256', $sessionId) : null,
            'event_type' => $eventType,
            'traffic_source' => substr((string) ($request->input('traffic_source') ?: $request->header('X-Briksy-Traffic-Source')), 0, 80) ?: 'direct',
            'device_type' => substr((string) ($request->input('device_type') ?: $this->deviceType($request)), 0, 40),
            'platform' => substr((string) ($request->input('platform') ?: 'web'), 0, 40),
            'metadata' => $metadata,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            'occurred_at' => now(),
        ]);
    }

    public function summary(PropertyListing $property, ?string $from = null, ?string $to = null): array
    {
        $end = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        $start = $from ? Carbon::parse($from)->startOfDay() : now()->subDays(29)->startOfDay();
        $events = PropertyAnalyticsEvent::query()
            ->where('property_listing_id', $property->id)
            ->whereBetween('occurred_at', [$start, $end])
            ->get();
        $counts = $events->groupBy('event_type')->map->count();
        $visitors = $events->map(fn ($event) => $event->user_id ?: $event->anonymous_id ?: $event->session_id)->filter()->unique()->count();
        $views = (int) ($counts['property_view'] ?? 0);
        $impressions = (int) ($counts['property_impression'] ?? 0);
        $enquiries = $property->inquiries()->whereBetween('created_at', [$start, $end])->count();
        $saves = $property->favorites()->whereBetween('created_at', [$start, $end])->count();
        $series = $events->groupBy(fn ($event) => $event->occurred_at->toDateString())->map(function ($day) {
            $grouped = $day->groupBy('event_type')->map->count();
            return [
                'date' => $day->first()->occurred_at->toDateString(),
                'impressions' => (int) ($grouped['property_impression'] ?? 0),
                'views' => (int) ($grouped['property_view'] ?? 0),
                'enquiries' => 0,
                'saves' => (int) ($grouped['property_save'] ?? 0),
                'shares' => (int) ($grouped['property_share'] ?? 0),
            ];
        })->values();

        $enquiryDays = $property->inquiries()->whereBetween('created_at', [$start, $end])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count')->groupBy('date')->pluck('count', 'date');
        $series = $series->map(fn (array $row) => [...$row, 'enquiries' => (int) ($enquiryDays[$row['date']] ?? 0)]);

        return [
            'period' => ['from' => $start->toDateString(), 'to' => $end->toDateString()],
            'coverage_start' => optional($events->min('occurred_at'))->toDateString(),
            'metrics' => [
                'impressions' => $impressions,
                'views' => $views,
                'unique_visitors' => $visitors,
                'enquiries' => $enquiries,
                'saves' => $saves,
                'shares' => (int) ($counts['property_share'] ?? 0),
                'inspection_actions' => (int) (($counts['property_inspection_view'] ?? 0) + ($counts['property_inspection_registered'] ?? 0)),
                'floorplan_views' => (int) ($counts['property_floorplan_view'] ?? 0),
                'gallery_opens' => (int) ($counts['property_gallery_open'] ?? 0),
                'video_views' => (int) ($counts['property_video_play'] ?? 0),
                'phone_reveals' => (int) ($counts['property_phone_reveal'] ?? 0),
                'email_clicks' => (int) ($counts['property_email_click'] ?? 0),
                'conversion_rate' => $views > 0 ? round(($enquiries / $views) * 100, 2) : null,
            ],
            'breakdowns' => [
                'traffic_source' => $events->groupBy('traffic_source')->map->count()->sortDesc()->all(),
                'device_type' => $events->groupBy('device_type')->map->count()->sortDesc()->all(),
            ],
            'series' => $series,
        ];
    }

    private function deviceType(Request $request): string
    {
        $agent = strtolower((string) $request->userAgent());
        if (str_contains($agent, 'ipad') || str_contains($agent, 'tablet')) return 'tablet';
        if (str_contains($agent, 'mobile') || str_contains($agent, 'android')) return 'mobile';
        return 'desktop';
    }
}
