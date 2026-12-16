<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderEnquiry extends Model
{
    use HasUuids;
    protected $keyType = 'string'; public $incrementing = false;
    protected $fillable = ['organization_id', 'assigned_to', 'home_design_id', 'variant_id', 'display_home_id', 'house_land_package_id', 'enquiry_type', 'name', 'email', 'mobile_number', 'preferred_contact_method', 'privacy_acknowledged', 'land_status', 'budget', 'timeline', 'message', 'internal_notes', 'preferences', 'selection_snapshot', 'status', 'is_urgent', 'contacted_at', 'closed_at', 'follow_up_at'];
    protected function casts(): array { return ['preferences' => 'array', 'selection_snapshot' => 'array', 'privacy_acknowledged' => 'boolean', 'is_urgent' => 'boolean', 'contacted_at' => 'datetime', 'closed_at' => 'datetime', 'follow_up_at' => 'datetime']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function homeDesign(): BelongsTo { return $this->belongsTo(HomeDesign::class); }
    public function displayHome(): BelongsTo { return $this->belongsTo(BuilderDisplayHome::class); }
    public function houseLandPackage(): BelongsTo { return $this->belongsTo(BuilderHouseLandPackage::class); }
    public function assignedTo(): BelongsTo { return $this->belongsTo(User::class, 'assigned_to'); }
    public function events(): HasMany { return $this->hasMany(BuilderEnquiryEvent::class, 'builder_enquiry_id')->latest(); }
    public function communications(): HasMany { return $this->hasMany(BuilderEnquiryCommunication::class, 'builder_enquiry_id')->latest('occurred_at'); }
}
