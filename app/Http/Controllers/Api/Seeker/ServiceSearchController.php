<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\Seeker\ServiceResource;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\SubscriptionAddon;
use App\Support\Query\ApiQueryBuilder;
use App\Support\Business\PlanCapabilityResolver;
use Illuminate\Http\Request;

class ServiceSearchController extends Controller
{
    public function index(Request $request)
    {
        $query = Service::query()
            ->where('is_active', true)
            ->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('is_verified', true))
            ->with(['organization.currentSubscription.plan', 'organization.currentSubscription.addons.addon', 'serviceCategory', 'media', 'marketingReels']);

        ApiQueryBuilder::applySearch($query, $request->string('search')->toString(), ['name', 'title', 'category', 'description']);

        foreach (['category', 'organization_id'] as $field) {
            if ($request->filled($field)) {
                if ($field === 'category') {
                    $category = ServiceCategory::query()
                        ->where('slug', $request->input($field))
                        ->where('is_active', true)
                        ->first();
                    $query->where(function ($serviceQuery) use ($category, $request): void {
                        $serviceQuery->whereRaw('LOWER(category) = ?', [strtolower($category?->name ?? $request->input('category'))]);
                        if ($category) {
                            $serviceQuery->orWhereHas('serviceCategory', fn ($categoryQuery) => $categoryQuery->whereKey($category->id));
                        }
                    });
                } else {
                    $query->where($field, $request->input($field));
                }
            }
        }

        if ($request->filled('organization_slug')) {
            $query->whereHas('organization', fn ($organizationQuery) => $organizationQuery->where('slug', $request->string('organization_slug')->toString()));
        }

        $this->applyExclusiveOrdering($query);
        $query->orderBy('name');
        $services = $query->paginate(min(max((int) $request->input('per_page', 24), 1), 100))->withQueryString();
        $resolver = app(PlanCapabilityResolver::class);
        $services->setCollection($services->getCollection()->filter(fn (Service $service): bool =>
            $resolver->serviceCategoryAllowedForOrganization($service->organization, $service->slug ?: $service->category)
        )->values());

        return $this->paginated(ServiceResource::collection($services), $services, 'Services retrieved successfully.');
    }

    public function show(Service $service)
    {
        abort_unless($service->is_active && $service->organization?->is_verified, 404);
        abort_unless(app(PlanCapabilityResolver::class)->serviceCategoryAllowedForOrganization($service->organization, $service->slug ?: $service->category), 404);
        $service->load(['organization.currentSubscription.plan', 'organization.currentSubscription.addons.addon', 'serviceCategory', 'media', 'marketingReels']);

        return $this->success(new ServiceResource($service), 'Service retrieved successfully.');
    }

    private function applyExclusiveOrdering(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $exclusive = SubscriptionAddon::query()
            ->join('subscriptions', 'subscriptions.id', '=', 'subscription_addons.subscription_id')
            ->join('addons', 'addons.id', '=', 'subscription_addons.addon_id')
            ->whereColumn('subscriptions.organization_id', 'services.organization_id')
            ->whereIn('subscriptions.status', ['active', 'trialing'])
            ->where(function ($addonQuery): void {
                $addonQuery->where('addons.feature_key', 'briksy_exclusive')
                    ->orWhere('addons.slug', 'briksy-exclusive');
            })
            ->where(function ($periodQuery): void {
                $periodQuery->whereNull('subscriptions.current_period_start')
                    ->orWhere('subscriptions.current_period_start', '<=', now());
            })
            ->where(function ($periodQuery): void {
                $periodQuery->whereNull('subscriptions.current_period_end')
                    ->orWhere('subscriptions.current_period_end', '>=', now());
            })
            ->selectRaw('1')
            ->limit(1);

        // Preserve service columns while adding the computed ordering flag.
        $query->addSelect(['has_briksy_exclusive' => $exclusive])->orderByDesc('has_briksy_exclusive');
    }
}
