<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Seeker\AddCollectionPropertyRequest;
use App\Http\Requests\Api\Seeker\StoreCollectionRequest;
use App\Http\Requests\Api\Seeker\UpdateCollectionRequest;
use App\Http\Resources\Seeker\CollectionResource;
use App\Http\Resources\Seeker\CollectionItemResource;
use App\Http\Resources\Seeker\PropertyListingResource;
use App\Models\Collection;
use App\Models\Organization;
use App\Models\PropertyListing;
use App\Models\Service;
use App\Services\CollectionAssignmentService;
use App\Services\PublicVisibilityService;
use App\Http\Requests\Api\Seeker\CollectionItemRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class CollectionController extends Controller
{
    public function __construct(private readonly PublicVisibilityService $visibility) {}

    public function index(CollectionAssignmentService $collectionAssignmentService): JsonResponse
    {
        $userId = request()->user()->id;
        $collectionAssignmentService->ensureDefault(request()->user());
        $propertyId = request()->query('property_id');
        $targetType = request()->query('target_type');
        $targetId = request()->query('target_id');

        $query = Collection::query()
            ->where('user_id', $userId)
            ->withCount(['items' => fn ($itemsQuery) => $this->applyVisibleItemQuery($itemsQuery), 'properties' => fn ($propertiesQuery) => $propertiesQuery->visibleToSeekers()])
            ->when($propertyId, fn ($collectionQuery) => $collectionQuery->withExists([
                    'properties as contains_property' => fn ($propertyQuery) => $propertyQuery->visibleToSeekers()->whereKey($propertyId),
            ]))
            ->when($targetType && $targetId, fn ($collectionQuery) => $collectionQuery->withExists([
                'items as contains_item' => fn ($itemQuery) => $itemQuery
                    ->where('collectable_type', $this->targetClass($targetType))
                    ->where('collectable_id', $targetId),
            ]))
            ->orderByDesc('updated_at');

        $collections = $query->get();

        // Collection cards use the newest saved property/service images as their
        // preview. Keep this optional so the existing collection API remains
        // lightweight for callers that do not request previews.
        if (str_contains((string) request()->query('include'), 'preview_images')) {
            $collections->each(function (Collection $collection): void {
                $collection->preview_images = $collection->items()
                    ->whereIn('collectable_type', [PropertyListing::class, Service::class])
                    ->with(['collectable' => function ($morphQuery): void {
                        $morphQuery->morphWith([
                            PropertyListing::class => ['media'],
                            Service::class => ['media', 'serviceCategory'],
                        ]);
                    }])
                    ->latest()
                    ->limit(4)
                    ->get()
                    ->map(function ($item): ?string {
                        $target = $item->collectable;
                        if (! $target) {
                            return null;
                        }

                        if ($target instanceof PropertyListing && ! $target->visibleToSeekers()->whereKey($target->getKey())->exists()) {
                            return null;
                        }

                        if ($target instanceof Service && ! $target->is_active) {
                            return null;
                        }

                        $media = $target->media->first(fn ($media) => $media->media_type === 'image' && filled($media->file_url));
                        if (! $media) {
                            return null;
                        }

                        $mediaPath = $target instanceof Service ? 'api/service-media' : 'api/media';
                        return rtrim(request()->getSchemeAndHttpHost(), '/').'/'.$mediaPath.'/'.$media->id;
                    })
                    ->filter()
                    ->values()
                    ->all();
            });
        }

        return $this->success(CollectionResource::collection($collections), 'Collections retrieved successfully.');
    }

    public function store(StoreCollectionRequest $request): JsonResponse
    {
        $collection = Collection::query()->create([
            'user_id' => $request->user()->id,
            'name' => $request->validated('name'),
            'is_default' => false,
        ]);

        return $this->created(new CollectionResource($collection->loadCount('properties')), 'Collection created successfully.');
    }

    public function update(UpdateCollectionRequest $request, Collection $collection): JsonResponse
    {
        $this->owned($collection);
        abort_if($collection->is_default && $request->validated('name') !== 'Liked', 422, 'The default Liked collection cannot be renamed.');
        $collection->update(['name' => $request->validated('name')]);

        return $this->success(new CollectionResource($collection->loadCount('properties')), 'Collection renamed successfully.');
    }

    public function destroy(Collection $collection): JsonResponse
    {
        $this->owned($collection);
        abort_if($collection->is_default, 422, 'The default Liked collection cannot be deleted.');
        $collection->delete();

        return $this->success(null, 'Collection deleted successfully.');
    }

    public function properties(Collection $collection)
    {
        $this->owned($collection);
        $properties = PropertyListing::query()
            ->join('collection_items', function ($join) use ($collection): void {
                $join->on('collection_items.collectable_id', '=', 'property_listings.id')
                    ->where('collection_items.collection_id', $collection->id)
                    ->where('collection_items.collectable_type', PropertyListing::class);
            })
            ->select('property_listings.*')
            ->visibleToSeekers()
            ->with(['organization.organizationType', 'organization.currentSubscription.plan', 'propertyType', 'media', 'features.group'])
            ->withExists(['favorites as is_favourite' => fn ($favoriteQuery) => $favoriteQuery->where('user_id', request()->user()->id)])
            ->latest('collection_items.created_at')
            ->paginate(24)
            ->withQueryString();

        return $this->paginated(PropertyListingResource::collection($properties), $properties, 'Collection properties retrieved successfully.');
    }

    public function items(Collection $collection)
    {
        $this->owned($collection);

        $items = $collection->items()
            ->where(fn ($itemsQuery) => $this->applyVisibleItemQuery($itemsQuery))
            ->with(['collectable' => function ($morphQuery): void {
                $morphQuery->morphWith([
                    PropertyListing::class => ['organization.organizationType', 'propertyType', 'media', 'features.group'],
                    Organization::class => ['organizationType', 'services'],
                    Service::class => ['organization', 'media', 'serviceCategory'],
                ]);
            }])
            ->latest()
            ->paginate(24)
            ->withQueryString();

        return $this->paginated(CollectionItemResource::collection($items), $items, 'Collection items retrieved successfully.');
    }

    public function add(AddCollectionPropertyRequest $request, Collection $collection): JsonResponse
    {
        $this->owned($collection);
        $property = PropertyListing::query()->visibleToSeekers()->findOrFail($request->validated('property_id'));
        $collection->properties()->syncWithoutDetaching([
            $property->id => ['id' => (string) Str::uuid()],
        ]);

        return $this->success(new CollectionResource($collection->loadCount('properties')), 'Property added to Collection successfully.');
    }

    public function remove(Collection $collection, PropertyListing $property): JsonResponse
    {
        $this->owned($collection);
        $collection->properties()->detach($property->id);

        return $this->success(null, 'Property removed from Collection successfully.');
    }

    public function addItem(CollectionItemRequest $request, Collection $collection): JsonResponse
    {
        $this->owned($collection);
        $type = $request->validated('type');
        $targetClass = $this->targetClass($type);
        $targetQuery = $targetClass::query();
        if ($targetClass === PropertyListing::class) {
            $targetQuery->visibleToSeekers();
        }
        $target = $targetQuery->findOrFail($request->validated('target_id'));

        abort_unless($this->visibility->target($target), 404);

        $collection->items()->firstOrCreate([
            'collectable_type' => $targetClass,
            'collectable_id' => $target->getKey(),
        ], ['id' => (string) Str::uuid()]);

        return $this->success(new CollectionResource($collection->loadCount(['items', 'properties'])), 'Item added to Collection successfully.');
    }

    public function removeItem(Collection $collection, string $type, string $target): JsonResponse
    {
        $this->owned($collection);
        $collection->items()
            ->where('collectable_type', $this->targetClass($type))
            ->where('collectable_id', $target)
            ->delete();

        return $this->success(null, 'Item removed from Collection successfully.');
    }

    private function targetClass(string $type): string
    {
        return match ($type) {
            'property' => PropertyListing::class,
            'service' => Service::class,
            'organization' => Organization::class,
            default => abort(422, 'Invalid Collection item type.'),
        };
    }

    private function owned(Collection $collection): void
    {
        abort_unless($collection->user_id === request()->user()->id, 404);
    }

    private function applyVisibleItemQuery($query): void
    {
        $query->where(function ($itemsQuery): void {
            $itemsQuery
                ->where(function ($item): void {
                    $item->where('collectable_type', PropertyListing::class)->whereExists(function ($property): void {
                        $property->selectRaw('1')->from('property_listings')
                            ->whereColumn('property_listings.id', 'collection_items.collectable_id')
                            ->whereNull('property_listings.deleted_at')
                            ->whereIn('property_listings.status', ['Published', 'Approved']);
                    });
                })
                ->orWhere(function ($item): void {
                    $item->where('collectable_type', Service::class)->whereExists(function ($service): void {
                        $service->selectRaw('1')->from('services')
                            ->whereColumn('services.id', 'collection_items.collectable_id')
                            ->whereNull('services.deleted_at')
                            ->where('services.is_active', true)
                            ->whereExists(function ($organization): void {
                                $organization->selectRaw('1')->from('organizations')
                                    ->join('organization_types', 'organization_types.id', '=', 'organizations.type_id')
                                    ->whereColumn('organizations.id', 'services.organization_id')
                                    ->whereNull('organizations.deleted_at')
                                    ->where('organizations.is_verified', true)
                                    ->where('organization_types.is_active', true);
                            });
                    });
                })
                ->orWhere(function ($item): void {
                    $item->where('collectable_type', Organization::class)->whereExists(function ($organization): void {
                        $organization->selectRaw('1')->from('organizations')
                            ->join('organization_types', 'organization_types.id', '=', 'organizations.type_id')
                            ->whereColumn('organizations.id', 'collection_items.collectable_id')
                            ->whereNull('organizations.deleted_at')
                            ->where('organization_types.is_active', true);
                    });
                });
        });
    }
}
