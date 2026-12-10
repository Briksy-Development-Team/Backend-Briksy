<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Media extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'property_listing_media';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'property_listing_id',
        'builder_project_id',
        'home_design_id',
        'builder_profile_id',
        'builder_display_home_id',
        'builder_house_land_package_id',
        'agent_profile_id',
        'file_url',
        'media_type',
        'document_category',
        'is_primary',
        'sort_order',
    ];

    public function propertyListing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }

    public function builderProject(): BelongsTo
    {
        return $this->belongsTo(BuilderProject::class);
    }

    public function homeDesign(): BelongsTo
    {
        return $this->belongsTo(HomeDesign::class);
    }

    public function builderProfile(): BelongsTo
    {
        return $this->belongsTo(BuilderProfile::class, 'builder_profile_id');
    }

    public function displayHome(): BelongsTo
    {
        return $this->belongsTo(BuilderDisplayHome::class, 'builder_display_home_id');
    }

    public function houseLandPackage(): BelongsTo
    {
        return $this->belongsTo(BuilderHouseLandPackage::class, 'builder_house_land_package_id');
    }

    public function agentProfile(): BelongsTo
    {
        return $this->belongsTo(AgentProfile::class, 'agent_profile_id');
    }
}
