<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BuilderAnalyticsEvent extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['organization_id', 'home_design_id', 'display_home_id', 'house_land_package_id', 'event_type', 'user_id', 'anonymous_id', 'session_id', 'traffic_source', 'device_type', 'platform', 'metadata', 'idempotency_key', 'occurred_at'];
    protected function casts(): array { return ['metadata' => 'array', 'occurred_at' => 'datetime']; }
}
