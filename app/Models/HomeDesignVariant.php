<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeDesignVariant extends Model
{
    use HasUuids, SoftDeletes;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['home_design_id', 'name', 'reference', 'status', 'specifications', 'pricing', 'minimum_lot_requirements', 'floorplans'];
    protected function casts(): array { return ['specifications' => 'array', 'pricing' => 'array', 'minimum_lot_requirements' => 'array', 'floorplans' => 'array']; }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
}
