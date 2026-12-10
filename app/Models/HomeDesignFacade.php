<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeDesignFacade extends Model
{
    use HasUuids, SoftDeletes;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['home_design_id', 'name', 'description', 'architectural_style', 'classification', 'additional_cost', 'images', 'variant_ids', 'status', 'is_primary'];
    protected function casts(): array { return ['additional_cost' => 'decimal:2', 'images' => 'array', 'variant_ids' => 'array', 'is_primary' => 'boolean']; }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
}
