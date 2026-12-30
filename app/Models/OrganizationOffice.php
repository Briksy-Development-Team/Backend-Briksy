<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationOffice extends Model
{
    use HasUuids;

    protected $table = 'organization_offices';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'organization_id', 'name', 'address', 'state', 'postcode',
        'latitude', 'longitude', 'contact_phone', 'contact_email',
    ];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
