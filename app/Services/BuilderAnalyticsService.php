<?php

namespace App\Services;

use App\Models\BuilderAnalyticsEvent;
use App\Models\BuilderDisplayHome;
use App\Models\HomeDesign;
use App\Models\HomeDesignFacade;
use App\Models\HomeDesignInteriorOption;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class BuilderAnalyticsService
{
    public const EVENTS = ['builder_profile_view', 'home_design_view', 'home_design_save', 'home_design_unsave', 'home_design_share', 'variant_selected', 'facade_selected', 'interior_option_selected', 'floorplan_view', 'display_home_view', 'house_land_package_view', 'builder_enquiry_started', 'builder_enquiry_submitted', 'builder_quotation_request', 'display_home_appointment_request', 'information_pack_request', 'brochure_download'];

    public function record(Request $request, string $organizationId, string $eventType, array $entities = [], array $metadata = []): void
    {
        if (!Schema::hasTable('builder_analytics_events') || !in_array($eventType, self::EVENTS, true)) return;
        $anonymous = substr((string) ($request->header('X-Briksy-Visitor') ?: $request->cookie('briksy_visitor')), 0, 128);
        $session = substr((string) $request->header('X-Briksy-Session'), 0, 128);
        $key = substr((string) $request->header('Idempotency-Key'), 0, 160);
        if ($key !== '' && BuilderAnalyticsEvent::query()->where('organization_id', $organizationId)->where('idempotency_key', $key)->exists()) return;
        BuilderAnalyticsEvent::create([
            'organization_id' => $organizationId,
            'home_design_id' => $entities['home_design_id'] ?? null,
            'display_home_id' => $entities['display_home_id'] ?? null,
            'house_land_package_id' => $entities['house_land_package_id'] ?? null,
            'event_type' => $eventType,
            'user_id' => $request->user('sanctum')?->id,
            'anonymous_id' => $anonymous !== '' ? hash('sha256', $anonymous) : null,
            'session_id' => $session !== '' ? hash('sha256', $session) : null,
            'traffic_source' => substr((string) ($request->input('traffic_source') ?: $request->header('X-Briksy-Traffic-Source') ?: 'direct'), 0, 80),
            'device_type' => $this->deviceType($request),
            'platform' => substr((string) ($request->input('platform') ?: 'web'), 0, 40),
            'metadata' => $metadata,
            'idempotency_key' => $key !== '' ? $key : null,
            'occurred_at' => now(),
        ]);
    }

    public function summary(string $organizationId, ?string $from = null, ?string $to = null, ?string $homeDesignId = null): array
    {
        $start = $from ? Carbon::parse($from)->startOfDay() : now()->subDays(29)->startOfDay();
        $end = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        $events = BuilderAnalyticsEvent::query()->where('organization_id', $organizationId)->whereBetween('occurred_at', [$start, $end])->when($homeDesignId, fn ($query) => $query->where('home_design_id', $homeDesignId))->get();
        $counts = $events->groupBy('event_type')->map->count();
        $visitors = $events->map(fn ($event) => $event->user_id ?: $event->anonymous_id ?: $event->session_id)->filter()->unique()->count();
        $views = (int) (($counts['builder_profile_view'] ?? 0) + ($counts['home_design_view'] ?? 0) + ($counts['display_home_view'] ?? 0) + ($counts['house_land_package_view'] ?? 0));
        $enquiries = (int) ($counts['builder_enquiry_submitted'] ?? 0);
        $popularDesigns = $this->popularDesigns($events, $organizationId);
        $popularFacades = $this->popularOptions($events, 'facade_selected', 'facade_id', HomeDesignFacade::class);
        $popularInteriorOptions = $this->popularOptions($events, 'interior_option_selected', 'interior_option_id', HomeDesignInteriorOption::class);
        $insights = $this->insights($events, $popularDesigns, $organizationId);
        $series = $events->groupBy(fn ($event) => Carbon::parse($event->occurred_at)->toDateString())->map(function ($dayEvents, $date): array {
            $dayCounts = $dayEvents->groupBy('event_type')->map->count();
            return ['date' => $date, 'views' => (int) (($dayCounts['builder_profile_view'] ?? 0) + ($dayCounts['home_design_view'] ?? 0) + ($dayCounts['display_home_view'] ?? 0) + ($dayCounts['house_land_package_view'] ?? 0)), 'design_views' => (int) ($dayCounts['home_design_view'] ?? 0), 'enquiries' => (int) ($dayCounts['builder_enquiry_submitted'] ?? 0), 'saves' => (int) ($dayCounts['home_design_save'] ?? 0), 'shares' => (int) ($dayCounts['home_design_share'] ?? 0)];
        })->sortKeys()->values()->all();
        return ['period' => ['from' => $start->toDateString(), 'to' => $end->toDateString()], 'metrics' => ['views' => $views, 'unique_visitors' => $visitors, 'enquiries' => $enquiries, 'saves' => (int) ($counts['home_design_save'] ?? 0), 'shares' => (int) ($counts['home_design_share'] ?? 0), 'profile_views' => (int) ($counts['builder_profile_view'] ?? 0), 'enquiry_starts' => (int) ($counts['builder_enquiry_started'] ?? 0), 'design_views' => (int) ($counts['home_design_view'] ?? 0), 'display_home_views' => (int) ($counts['display_home_view'] ?? 0), 'package_views' => (int) ($counts['house_land_package_view'] ?? 0), 'quotation_requests' => (int) ($counts['builder_quotation_request'] ?? 0), 'display_home_appointments' => (int) ($counts['display_home_appointment_request'] ?? 0), 'information_pack_requests' => (int) ($counts['information_pack_request'] ?? 0), 'brochure_downloads' => (int) ($counts['brochure_download'] ?? 0), 'floorplan_views' => (int) ($counts['floorplan_view'] ?? 0), 'facade_selections' => (int) ($counts['facade_selected'] ?? 0), 'interior_option_selections' => (int) ($counts['interior_option_selected'] ?? 0), 'conversion_rate' => $views > 0 ? round(($enquiries / $views) * 100, 2) : null], 'series' => $series, 'popular_designs' => $popularDesigns, 'popular_facades' => $popularFacades, 'popular_interior_options' => $popularInteriorOptions, 'insights' => $insights, 'breakdowns' => ['event_type' => $counts->sortDesc()->all(), 'traffic_source' => $events->groupBy('traffic_source')->map->count()->sortDesc()->all(), 'device_type' => $events->groupBy('device_type')->map->count()->sortDesc()->all()]];
    }

    private function popularDesigns($events, string $organizationId): array
    {
        $ids = $events->where('event_type', 'home_design_view')->pluck('home_design_id')->filter()->countBy()->sortDesc();
        if ($ids->isEmpty()) return [];
        $designs = HomeDesign::query()->where('organization_id', $organizationId)->whereIn('id', $ids->keys())->get()->keyBy('id');
        return $ids->map(fn ($count, $id): array => ['id' => $id, 'name' => $designs->get($id)?->name ?? 'Archived design', 'views' => $count])->values()->take(10)->all();
    }

    private function popularOptions($events, string $eventType, string $metadataKey, string $model): array
    {
        $ids = $events->where('event_type', $eventType)->map(fn ($event) => data_get($event->metadata, $metadataKey))->filter()->countBy()->sortDesc();
        if ($ids->isEmpty()) return [];
        $options = $model::query()->whereIn('id', $ids->keys())->get()->keyBy('id');
        return $ids->map(fn ($count, $id): array => ['id' => $id, 'name' => $options->get($id)?->name ?? 'Archived option', 'selections' => $count])->values()->take(10)->all();
    }

    private function insights($events, array $popularDesigns, string $organizationId): array
    {
        $insights = [];
        $top = $popularDesigns[0] ?? null;
        if ($top) $insights[] = ['type' => 'popular_design', 'message' => sprintf('%s is your most viewed Home Design in this period (%d views).', $top['name'], $top['views'])];
        foreach ($popularDesigns as $design) {
            $views = $events->where('event_type', 'home_design_view')->where('home_design_id', $design['id'])->count();
            $enquiries = $events->where('event_type', 'builder_enquiry_submitted')->where('home_design_id', $design['id'])->count();
            if ($views >= 5 && $enquiries === 0) {
                $insights[] = ['type' => 'low_enquiry_conversion', 'message' => sprintf('%s has %d views but no recorded enquiries in this period.', $design['name'], $views)];
                break;
            }
        }
        if ($top && !BuilderDisplayHome::query()->where('organization_id', $organizationId)->where('home_design_id', $top['id'])->where('status', 'published')->exists()) {
            $insights[] = ['type' => 'missing_display_home', 'message' => sprintf('%s has no associated published Display Home.', $top['name'])];
        }
        return $insights;
    }

    private function deviceType(Request $request): string
    {
        $agent = strtolower((string) $request->userAgent());
        return str_contains($agent, 'ipad') || str_contains($agent, 'tablet') ? 'tablet' : (str_contains($agent, 'mobile') || str_contains($agent, 'android') ? 'mobile' : 'desktop');
    }
}
