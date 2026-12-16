<?php

namespace App\Http\Controllers\Api\Seeker;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Seeker\ReviewIndexRequest;
use App\Http\Requests\Api\Seeker\StoreReviewRequest;
use App\Http\Resources\Seeker\ReviewResource;
use App\Models\Review;
use App\Models\Inquiry;
use App\Models\BuilderEnquiry;
use App\Models\PropertyListing;
use App\Support\Query\ApiQueryBuilder;
use Illuminate\Http\JsonResponse;

class ReviewController extends Controller
{
    public function eligibility(\Illuminate\Http\Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);

        [$organizationId, $propertyId] = $this->resolveTarget($request);
        $hasEnquiry = $this->hasEnquiry($user->id, $user->email, $organizationId);
        $existing = Review::query()->where('user_id', $user->id)
            ->when($organizationId, fn ($query) => $query->where('organization_id', $organizationId))
            ->when($propertyId, fn ($query) => $query->where('property_listing_id', $propertyId))
            ->latest()->first();

        return $this->success([
            'eligible' => $hasEnquiry && !$existing,
            'has_enquiry' => $hasEnquiry,
            'existing_review' => $existing ? new ReviewResource($existing) : null,
        ], 'Review eligibility retrieved successfully.');
    }

    public function index(ReviewIndexRequest $request): JsonResponse
    {
        $userId = $this->resolveUserId($request);

        if ($userId === null) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $query = Review::query()->where('user_id', $userId)->latest();

        if ($request->filled('organization_id')) {
            $query->where('organization_id', $request->input('organization_id'));
        }

        if ($request->filled('property_listing_id')) {
            $query->where('property_listing_id', $request->input('property_listing_id'));
        }

        ApiQueryBuilder::applySort($query, $request->sort(), $request->direction(), $request->allowedSorts(), 'created_at');

        $reviews = $query->paginate($request->perPage())->withQueryString();

        return $this->paginated(
            ReviewResource::collection($reviews),
            $reviews,
            'Reviews retrieved successfully.'
        );
    }

    public function store(StoreReviewRequest $request): JsonResponse
    {
        $userId = $request->user()?->id;

        if ($userId === null) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        [$organizationId, $propertyId] = $this->resolveTarget($request);
        abort_unless($this->hasEnquiry($userId, $request->user()->email, $organizationId), 403, 'Reviews can only be submitted by customers who enquired through Briksy.');

        $alreadyReviewed = Review::query()->where('user_id', $userId)
            ->when($organizationId, fn ($query) => $query->where('organization_id', $organizationId))
            ->when($propertyId, fn ($query) => $query->where('property_listing_id', $propertyId))
            ->exists();
        abort_if($alreadyReviewed, 422, 'You have already reviewed this profile.');

        $review = Review::query()->create([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'property_listing_id' => $propertyId,
            'rating' => $request->input('rating'),
            'comment' => $request->input('comment'),
        ]);

        return $this->created(
            new ReviewResource($review),
            'Review created successfully.'
        );
    }

    protected function resolveUserId(ReviewIndexRequest|StoreReviewRequest|\Illuminate\Http\Request $request): ?string
    {
        return $request->user()?->id;
    }

    private function resolveTarget(\Illuminate\Http\Request $request): array
    {
        $propertyId = $request->input('property_listing_id');
        $organizationId = $request->input('organization_id');
        if ($propertyId && !$organizationId) {
            $organizationId = PropertyListing::query()->whereKey($propertyId)->value('org_id');
        }
        return [$organizationId, $propertyId];
    }

    private function hasEnquiry(string $userId, ?string $email, ?string $organizationId): bool
    {
        if (!$organizationId) return false;
        return Inquiry::query()->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->where('user_id', $userId)->when($email, fn ($q) => $q->orWhere('seeker_email', $email)))
            ->exists()
            || BuilderEnquiry::query()->where('organization_id', $organizationId)->when($email, fn ($query) => $query->where('email', $email))->exists();
    }
}
