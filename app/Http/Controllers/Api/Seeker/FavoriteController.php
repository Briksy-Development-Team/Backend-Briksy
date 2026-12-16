<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Seeker\FavoriteIndexRequest;
use App\Http\Requests\Api\Seeker\StoreFavoriteRequest;
use App\Http\Resources\Seeker\FavoriteResource;
use App\Models\Favorite;
use App\Models\Organization;
use App\Models\HomeDesign;
use App\Models\AgentProfile;
use App\Models\PropertyListing;
use App\Models\Service;
use App\Services\CollectionAssignmentService;
use App\Services\PropertyAnalyticsService;
use App\Services\BuilderAnalyticsService;
use App\Services\PublicVisibilityService;
use App\Support\Properties\PropertyWorkflow;
use Illuminate\Http\JsonResponse;

class FavoriteController extends Controller
{
    public function __construct(private readonly PropertyAnalyticsService $analytics, private readonly BuilderAnalyticsService $builderAnalytics, private readonly PublicVisibilityService $visibility) {}

    public function index(FavoriteIndexRequest $request): JsonResponse
    {
        $userId = $request->user()->id;

        $query = Favorite::query()
            ->where('user_id', $userId)
            ->with('favoritable')
            ->latest();

        if ($request->input('type') === 'property') {
            $query->where('favoritable_type', PropertyListing::class);
        }

        if ($request->input('type') === 'organization') {
            $query->where('favoritable_type', Organization::class);
        }

        if ($request->input('type') === 'service') {
            $query->where('favoritable_type', Service::class);
        }

        if ($request->input('type') === 'home_design') {
            $query->where('favoritable_type', HomeDesign::class);
        }

        $favorites = $query->paginate($request->perPage())->withQueryString();
        $favorites->setCollection($favorites->getCollection()->filter(fn (Favorite $favorite): bool => $this->isPublicFavorite($favorite))->values());

        return $this->paginated(
            FavoriteResource::collection($favorites),
            $favorites,
            'Favorites retrieved successfully.'
        );
    }

    public function store(StoreFavoriteRequest $request, CollectionAssignmentService $collectionAssignmentService): JsonResponse
    {
        $userId = $request->user()->id;

        $targetClass = match ($request->input('type')) {
            'property' => PropertyListing::class,
            'service' => Service::class,
            'home_design' => HomeDesign::class,
            default => Organization::class,
        };
        $target = $targetClass::query()->findOrFail($request->input('target_id'));
        abort_unless($this->isPublicTarget($target), 404);

        $favorite = Favorite::withTrashed()->where([
            'user_id' => $userId,
            'favoritable_type' => $targetClass,
            'favoritable_id' => $target->getKey(),
        ])->first();

        if ($favorite?->trashed()) {
            $favorite->restore();
        }

        $favorite ??= Favorite::query()->create([
            'user_id' => $userId,
            'favoritable_type' => $targetClass,
            'favoritable_id' => $target->getKey(),
        ]);

        $favorite->load('favoritable');
        if ($target instanceof PropertyListing) {
            $this->analytics->record($target, $request, 'property_save');
        } elseif ($target instanceof HomeDesign) {
            $this->builderAnalytics->record($request, $target->organization_id, 'home_design_save', ['home_design_id' => $target->id]);
        }
        $collection = $collectionAssignmentService->assignAfterFavorite($request->user(), $target);

        $favoritePayload = (new FavoriteResource($favorite))->resolve($request);

        // Keep the original direct favorite shape while also exposing the
        // nested form used by newer clients.
        return $this->created(
            [...$favoritePayload, 'favorite' => $favoritePayload, ...$collection],
            'Favorite added successfully.'
        );
    }

    public function toggle(StoreFavoriteRequest $request, CollectionAssignmentService $collectionAssignmentService): JsonResponse
    {
        $userId = $request->user()->id;
        $targetClass = match ($request->input('type')) {
            'property' => PropertyListing::class,
            'service' => Service::class,
            'home_design' => HomeDesign::class,
            default => Organization::class,
        };
        $target = $targetClass::query()->findOrFail($request->input('target_id'));
        abort_unless($this->isPublicTarget($target), 404);

        $favorite = Favorite::withTrashed()->where([
            'user_id' => $userId,
            'favoritable_type' => $targetClass,
            'favoritable_id' => $target->getKey(),
        ])->first();

        if ($favorite) {
            if ($favorite->trashed()) {
                $favorite->restore();
                $favorite->load('favoritable');
                if ($target instanceof PropertyListing) {
                    $this->analytics->record($target, $request, 'property_save');
                } elseif ($target instanceof HomeDesign) {
                    $this->builderAnalytics->record($request, $target->organization_id, 'home_design_save', ['home_design_id' => $target->id]);
                }
                $collection = $collectionAssignmentService->assignAfterFavorite($request->user(), $target);

                return $this->created([
                    'favorite' => new FavoriteResource($favorite),
                    'action' => 'added',
                    ...$collection,
                ], 'Favorite added successfully.');
            }

            $favorite->delete();
            if ($target instanceof PropertyListing) {
                $this->analytics->record($target, $request, 'property_unsave');
            } elseif ($target instanceof HomeDesign) {
                $this->builderAnalytics->record($request, $target->organization_id, 'home_design_unsave', ['home_design_id' => $target->id]);
            }

            return $this->success([
                'favorite' => null,
                'action' => 'removed',
            ], 'Favorite removed successfully.');
        }

        $favorite = Favorite::query()->create([
            'user_id' => $userId,
            'favoritable_type' => $targetClass,
            'favoritable_id' => $target->getKey(),
        ]);

        $favorite->load('favoritable');
        if ($target instanceof PropertyListing) {
            $this->analytics->record($target, $request, 'property_save');
        } elseif ($target instanceof HomeDesign) {
            $this->builderAnalytics->record($request, $target->organization_id, 'home_design_save', ['home_design_id' => $target->id]);
        }
        $collection = $collectionAssignmentService->assignAfterFavorite($request->user(), $target);

        return $this->created([
            'favorite' => new FavoriteResource($favorite),
            'action' => 'added',
            ...$collection,
        ], 'Favorite added successfully.');
    }

    public function destroy(Favorite $favorite): JsonResponse
    {
        $userId = request()->user()->id;

        if ($favorite->user_id !== $userId) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to remove this favorite.',
            ], 403);
        }

        $favorite->delete();

        return $this->success(
            null,
            'Favorite removed successfully.'
        );
    }

    private function isPublicFavorite(Favorite $favorite): bool
    {
        $target = $favorite->favoritable;
        return $target !== null && $this->isPublicTarget($target);
    }

    private function isPublicTarget(object $target): bool
    {
        return $this->visibility->target($target);
    }
}
