<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Review extends Model
{
    use HasUuids, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'organization_id',
        'property_listing_id',
        'rating',
        'comment',
    ];

    protected static function booted(): void
    {
        $refresh = static function (Review $review): void {
            $organizationIds = collect([
                $review->organization_id,
                $review->getOriginal('organization_id'),
            ])->filter()->unique();

            foreach ($organizationIds as $organizationId) {
                $average = static::query()
                    ->where('organization_id', $organizationId)
                    ->avg('rating');

                Organization::query()
                    ->whereKey($organizationId)
                    ->update(['avg_org_rating' => $average === null ? 0 : round((float) $average, 2)]);
            }
        };

        static::saved($refresh);
        static::deleted($refresh);
        static::restored($refresh);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function propertyListing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }
}
