<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class InclusionPackage extends Model
{
    use HasUuids;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['organization_id', 'name', 'type', 'description', 'price', 'status', 'images', 'document_url'];
    protected function casts(): array { return ['price' => 'decimal:2', 'images' => 'array']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function homeDesigns(): BelongsToMany { return $this->belongsToMany(HomeDesign::class, 'home_design_inclusion_packages')->withPivot(['is_default', 'additional_cost']); }
}
