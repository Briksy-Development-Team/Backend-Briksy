<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;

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

    /**
     * Link the admin and super admin portals use to show this file. Image tags
     * cannot send a login token, so the link is signed. That lets owners see
     * files on drafts, which the public link refuses. The signature ignores the
     * host so it also works behind a proxy, and the expiry is rounded so the
     * browser can cache the file.
     */
    public function previewUrl(): ?string
    {
        if (!$this->file_url) {
            return null;
        }

        $path = (string) parse_url($this->file_url, PHP_URL_PATH);
        if (preg_match('#^https?://#i', $this->file_url) && !str_contains($path, '/storage/')) {
            return $this->file_url;
        }

        return rtrim(request()->getSchemeAndHttpHost(), '/').URL::temporarySignedRoute(
            'media.show',
            now()->startOfHour()->addHours(24),
            ['media' => $this->id, 'context' => 'admin'],
            absolute: false,
        );
    }

    public function toArray(): array
    {
        $data = parent::toArray();

        // Controllers that return the model itself check ownership first.
        if (request()->is('api/admin/*', 'api/super-admin/*') && request()->user()) {
            $data['url'] = $this->previewUrl();
        }

        return $data;
    }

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
