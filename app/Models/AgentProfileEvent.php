<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class AgentProfileEvent extends Model
{
    use HasUuids;

    protected $fillable = ['agent_profile_id', 'user_id', 'event_type', 'from_status', 'to_status', 'reason', 'metadata'];
    protected function casts(): array { return ['metadata' => 'array']; }
    public function profile(): BelongsTo { return $this->belongsTo(AgentProfile::class, 'agent_profile_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
