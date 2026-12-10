<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeDesignApprovalEvent extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['home_design_id', 'user_id', 'action', 'from_status', 'to_status', 'reason', 'metadata'];

    protected function casts(): array { return ['metadata' => 'array']; }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
