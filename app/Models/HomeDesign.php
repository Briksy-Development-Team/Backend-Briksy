<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HomeDesign extends Model
{
    use HasUuids, SoftDeletes;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['organization_id', 'created_by', 'name', 'reference', 'slug', 'category', 'collection', 'status', 'archived_from_status', 'is_featured', 'short_description', 'description', 'specifications', 'features', 'construction_information', 'pricing', 'service_areas', 'verification_status', 'reviewed_by', 'submitted_at', 'reviewed_at', 'published_at', 'rejection_reason'];
    protected function casts(): array { return ['is_featured' => 'boolean', 'specifications' => 'array', 'features' => 'array', 'construction_information' => 'array', 'pricing' => 'array', 'service_areas' => 'array', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime', 'published_at' => 'datetime']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function variants(): HasMany { return $this->hasMany(HomeDesignVariant::class); }
    public function facades(): HasMany { return $this->hasMany(HomeDesignFacade::class); }
    public function interiorOptions(): HasMany { return $this->hasMany(HomeDesignInteriorOption::class); }
    public function inclusionPackages(): BelongsToMany { return $this->belongsToMany(InclusionPackage::class, 'home_design_inclusion_packages')->withPivot(['is_default', 'additional_cost']); }
    public function favorites(): MorphMany { return $this->morphMany(Favorite::class, 'favoritable'); }
    public function media(): HasMany { return $this->hasMany(Media::class, 'home_design_id')->orderBy('sort_order'); }
    public function displayHomes(): HasMany { return $this->hasMany(BuilderDisplayHome::class); }
    public function houseLandPackages(): HasMany { return $this->hasMany(BuilderHouseLandPackage::class); }
    public function approvalEvents(): HasMany { return $this->hasMany(HomeDesignApprovalEvent::class)->latest(); }
}
