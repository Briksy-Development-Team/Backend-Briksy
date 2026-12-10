<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class BuilderProfileApprovalEvent extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'builder_profile_id',
        'user_id',
        'action',
        'from_status',
        'to_status',
        'reason',
    ];

    public function builderProfile(): BelongsTo
    {
        return $this->belongsTo(BuilderProfile::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
