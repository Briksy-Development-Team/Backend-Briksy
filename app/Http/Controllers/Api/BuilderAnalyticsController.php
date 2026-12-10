<?php

namespace App\Http\Controllers\Api;

use App\Models\Organization;
use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\HomeDesign;
use App\Services\BuilderAnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BuilderAnalyticsController extends Controller
{
    public function __construct(private readonly BuilderAnalyticsService $analytics) {}

    public function track(Request $request, Organization $organization)
    {
        $organization->loadMissing(['organizationType', 'builderProfile']);
        $data = $request->validate(['event_type' => ['required', 'string', Rule::in(BuilderAnalyticsService::EVENTS)], 'home_design_id' => ['nullable', 'uuid'], 'display_home_id' => ['nullable', 'uuid'], 'house_land_package_id' => ['nullable', 'uuid'], 'metadata' => ['nullable', 'array']]);
        if (!empty($data['home_design_id'])) {
            abort_unless(HomeDesign::query()->whereKey($data['home_design_id'])->where('organization_id', $organization->id)->where('status', \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED)->exists(), 422, 'The selected home design is not available.');
        }
        if (!empty($data['display_home_id'])) {
            $displayHome = BuilderDisplayHome::query()->whereKey($data['display_home_id'])->where('organization_id', $organization->id)->where('status', 'published')->with('homeDesign')->first();
            abort_unless($displayHome && (!$displayHome->homeDesign || $displayHome->homeDesign->status === \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED), 422, 'The selected display home is not available.');
        }
        if (!empty($data['house_land_package_id'])) {
            $package = BuilderHouseLandPackage::query()->whereKey($data['house_land_package_id'])->where('organization_id', $organization->id)->where('status', 'published')->with('homeDesign')->first();
            abort_unless($package && (!$package->homeDesign || $package->homeDesign->status === \App\Support\Properties\PropertyWorkflow::STATUS_PUBLISHED), 422, 'The selected package is not available.');
        }
        abort_unless($this->publicBuilderOrganization($organization), 404);
        $this->analytics->record($request, $organization->id, $data['event_type'], array_intersect_key($data, array_flip(['home_design_id', 'display_home_id', 'house_land_package_id'])), $data['metadata'] ?? []);
        return $this->success([], 'Builder analytics event recorded.');
    }

    public function admin(Request $request)
    {
        return $this->success($this->analytics->summary($request->user()->organization_id, $request->input('from'), $request->input('to'), $request->input('home_design_id')), 'Builder analytics retrieved successfully.');
    }

    public function superAdmin(Request $request, Organization $organization)
    {
        return $this->success($this->analytics->summary($organization->id, $request->input('from'), $request->input('to'), $request->input('home_design_id')), 'Builder analytics retrieved successfully.');
    }

    public function export(Request $request)
    {
        return $this->streamExport($request, (string) $request->user()->organization_id);
    }

    public function superAdminExport(Request $request, Organization $organization)
    {
        return $this->streamExport($request, (string) $organization->id);
    }

    private function streamExport(Request $request, string $organizationId)
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'home_design_id' => ['nullable', 'uuid'],
        ]);
        $start = !empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : now()->subDays(29)->startOfDay();
        $end = !empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : now()->endOfDay();
        $query = \App\Models\BuilderAnalyticsEvent::query()
            ->where('organization_id', $organizationId)
            ->whereBetween('occurred_at', [$start, $end])
            ->when($filters['home_design_id'] ?? null, fn ($builder, $id) => $builder->where('home_design_id', $id))
            ->orderBy('occurred_at');

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['occurred_at', 'event_type', 'home_design_id', 'display_home_id', 'house_land_package_id', 'user_id', 'traffic_source', 'device_type', 'platform', 'metadata']);
            foreach ($query->cursor() as $event) {
                fputcsv($output, [$event->occurred_at, $event->event_type, $event->home_design_id, $event->display_home_id, $event->house_land_package_id, $event->user_id, $event->traffic_source, $event->device_type, $event->platform, json_encode($event->metadata ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            fclose($output);
        }, 'builder-analytics-' . $start->toDateString() . '-to-' . $end->toDateString() . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function publicBuilderOrganization(Organization $organization): bool
    {
        return ($organization->organizationType?->is_active ?? false)
            && $organization->organizationType?->capability_profile === 'builder'
            && (!$organization->builderProfile || (bool) $organization->builderProfile->is_published);
    }
}
