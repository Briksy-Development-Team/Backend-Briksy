<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderHouseLandPackage extends Model
{
    use HasUuids, SoftDeletes;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['organization_id', 'home_design_id', 'variant_id', 'land_property_listing_id', 'name', 'slug', 'estate_name', 'lot_number', 'address', 'suburb', 'state', 'postcode', 'land_area_sqm', 'house_area_sqm', 'land_price', 'house_price', 'total_price', 'estimated_additional_costs', 'construction_status', 'availability_status', 'pricing_status', 'pricing_disclaimer', 'inclusions', 'description', 'images', 'status'];
    protected function casts(): array { return ['land_price' => 'decimal:2', 'house_price' => 'decimal:2', 'total_price' => 'decimal:2', 'land_area_sqm' => 'decimal:2', 'house_area_sqm' => 'decimal:2', 'estimated_additional_costs' => 'decimal:2', 'inclusions' => 'array', 'images' => 'array']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
    public function variant(): BelongsTo { return $this->belongsTo(HomeDesignVariant::class, 'variant_id'); }
    public function landPropertyListing(): BelongsTo { return $this->belongsTo(PropertyListing::class, 'land_property_listing_id'); }
    public function media(): HasMany { return $this->hasMany(Media::class, 'builder_house_land_package_id')->orderBy('sort_order'); }
    public function approvalEvents(): HasMany { return $this->hasMany(BuilderCatalogueApprovalEvent::class, 'catalogue_id')->where('catalogue_type', self::class)->latest(); }
}
