<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgentAnalyticsEvent extends Model
{
    use HasUuids;

    protected $fillable = ['agent_profile_id', 'organization_id', 'user_id', 'anonymous_id', 'event_type', 'traffic_source', 'device_type', 'metadata', 'occurred_at'];
    protected function casts(): array { return ['metadata' => 'array', 'occurred_at' => 'datetime']; }
}
