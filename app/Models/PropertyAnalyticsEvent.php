<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyAnalyticsEvent extends Model
{
    use HasUuids;

    protected $table = 'property_analytics_events';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'property_listing_id', 'organization_id', 'user_id', 'anonymous_id', 'session_id',
        'event_type', 'traffic_source', 'device_type', 'platform', 'metadata',
        'idempotency_key', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'occurred_at' => 'datetime'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class, 'property_listing_id');
    }
}
