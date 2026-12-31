<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Inquiry extends Model
{
    use HasUuids, SoftDeletes;
    
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'reference_no',
        'user_id',
        'property_listing_id',
        'message',
        'subject',
        'interested_in',
        'organization_id',
        'plan_id',
        'company_name',
        'abn',
        'staff_id',
        'agent_profile_id',
        'lead_source',
        'seeker_name',
        'seeker_email',
        'seeker_phone',
        'status',
        'is_urgent',
        'email_delivery_status',
        'email_delivery_error',
        'email_recipient',
        'email_sent_at',
    ];

    protected function casts(): array
    {
        return ['email_sent_at' => 'datetime', 'interested_in' => 'array', 'is_urgent' => 'boolean'];
    }

    public function getDisplayIdAttribute(): string
    {
        return $this->reference_no ?: $this->id;
    }

    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }

        return static::query()
            ->where('reference_no', $value)
            ->orWhere($this->getKeyName(), $value)
            ->first();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function propertyListing(): BelongsTo
    {
        return $this->belongsTo(PropertyListing::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function agentProfile(): BelongsTo
    {
        return $this->belongsTo(AgentProfile::class, 'agent_profile_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(InquiryNote::class)->latest();
    }

    public function checkoutInvitations()
    {
        return $this->hasMany(CheckoutInvitation::class);
    }
}
