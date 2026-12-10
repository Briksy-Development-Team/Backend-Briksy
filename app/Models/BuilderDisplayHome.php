<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderDisplayHome extends Model
{
    use HasUuids, SoftDeletes;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['organization_id', 'home_design_id', 'variant_id', 'name', 'slug', 'display_village', 'address', 'suburb', 'state', 'postcode', 'latitude', 'longitude', 'opening_hours', 'appointment_required', 'contact_phone', 'accessibility_information', 'is_temporarily_closed', 'availability_status', 'description', 'images', 'status'];
    protected function casts(): array { return ['latitude' => 'float', 'longitude' => 'float', 'opening_hours' => 'array', 'images' => 'array', 'appointment_required' => 'boolean', 'is_temporarily_closed' => 'boolean']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
    public function variant(): BelongsTo { return $this->belongsTo(HomeDesignVariant::class, 'variant_id'); }
    public function media(): HasMany { return $this->hasMany(Media::class, 'builder_display_home_id')->orderBy('sort_order'); }
    public function approvalEvents(): HasMany { return $this->hasMany(BuilderCatalogueApprovalEvent::class, 'catalogue_id')->where('catalogue_type', self::class)->latest(); }
}
