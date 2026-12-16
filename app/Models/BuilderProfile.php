<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderProfile extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['organization_id', 'tagline', 'short_introduction', 'company_description', 'specialisations', 'service_areas', 'brand_colours', 'website', 'google_reviews_url', 'social_links', 'abn', 'acn', 'licence_number', 'years_in_business', 'verification_status', 'is_published', 'faqs'];
    protected function casts(): array { return ['specialisations' => 'array', 'service_areas' => 'array', 'brand_colours' => 'array', 'social_links' => 'array', 'is_published' => 'boolean', 'faqs' => 'array']; }
    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function media(): HasMany { return $this->hasMany(Media::class, 'builder_profile_id')->orderBy('sort_order'); }
    public function approvalEvents(): HasMany { return $this->hasMany(BuilderProfileApprovalEvent::class)->latest(); }
}
