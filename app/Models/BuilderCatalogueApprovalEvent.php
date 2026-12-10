<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BuilderCatalogueApprovalEvent extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['catalogue_type', 'catalogue_id', 'user_id', 'action', 'from_status', 'to_status', 'reason', 'metadata'];
    protected function casts(): array { return ['metadata' => 'array']; }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
