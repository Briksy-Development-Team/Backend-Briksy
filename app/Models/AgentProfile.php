<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;

class AgentProfile extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'organization_id', 'user_id', 'agent_type_id', 'slug', 'display_name', 'designation',
        'tagline', 'short_introduction', 'biography', 'years_experience', 'experience_total_months', 'licence_number',
        'licence_state', 'qualifications', 'specialisations', 'service_areas', 'languages',
        'professional_email', 'professional_phone', 'website', 'google_reviews_url', 'social_links', 'photo_url',
        'cover_image_url', 'status', 'is_visible', 'submitted_at', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'qualifications' => 'array', 'specialisations' => 'array', 'service_areas' => 'array',
            'languages' => 'array', 'social_links' => 'array', 'is_visible' => 'boolean',
            'submitted_at' => 'datetime', 'published_at' => 'datetime',
        ];
    }

    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field !== null) return parent::resolveRouteBinding($value, $field);
        return static::query()->where('slug', $value)->orWhere($this->getKeyName(), $value)->first();
    }

    public function organization(): BelongsTo { return $this->belongsTo(Organization::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function agentType(): BelongsTo { return $this->belongsTo(OrganizationType::class, 'agent_type_id'); }
    public function properties(): BelongsToMany
    {
        return $this->belongsToMany(PropertyListing::class, 'property_agent_profiles', 'agent_profile_id', 'property_listing_id')->withPivot('role')->withTimestamps();
    }

    public function media(): HasMany { return $this->hasMany(Media::class, 'agent_profile_id')->orderBy('sort_order'); }
    public function events(): HasMany { return $this->hasMany(AgentProfileEvent::class, 'agent_profile_id')->latest(); }
    public function analyticsEvents(): HasMany { return $this->hasMany(AgentAnalyticsEvent::class, 'agent_profile_id'); }

    public function scopePubliclyVisible($query)
    {
        return $query->where('status', 'published')->where('is_visible', true)
            ->whereHas('agentType', fn ($typeQuery) => $typeQuery->where('module', 'Agents')->where('is_active', true))
            ->whereHas('user', fn ($userQuery) => $userQuery->whereNull('deleted_at'));
    }
}
