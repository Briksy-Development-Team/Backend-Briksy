<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SubscriptionPlan extends Model
{
    use HasUuids, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'name',
        'plan_family',
        'description',
        'monthly_price',
        'yearly_price',
        'currency',
        'billing_enabled',
        'show_price',
        'is_private',
        'stripe_monthly_price_id',
        'stripe_yearly_price_id',
        'trial_days',
        'stripe_price_id',
        'price',
        'property_limit',
        'popular',
        'features',
        'permissions',
        'is_active',
        'staff_seat_limit',
        'has_visitor_analytics',
        'ranking_priority',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'yearly_price' => 'decimal:2',
            'billing_enabled' => 'boolean',
            'show_price' => 'boolean',
            'is_private' => 'boolean',
            'trial_days' => 'integer',
            'price' => 'integer',
            'property_limit' => 'integer',
            'popular' => 'boolean',
            'is_active' => 'boolean',
            'has_visitor_analytics' => 'boolean',
            'features' => 'array',
            'permissions' => 'array',
        ];
    }

    /**
     * Active plans a business may see. Private plans are negotiated for one
     * customer, so only the organisation already on one can see it.
     */
    public function scopeVisibleTo(Builder $query, ?Organization $organization = null): void
    {
        $query->where('is_active', true)->where(function (Builder $query) use ($organization): void {
            $query->where('is_private', false);
            if ($organization?->plan_id) {
                $query->orWhere('id', $organization->plan_id);
            }
        });
    }

    public function isVisibleTo(?Organization $organization): bool
    {
        return $this->is_active && (!$this->is_private || ($organization && $organization->plan_id === $this->id));
    }

    /** The website shows "Contact us" instead of a price for these plans. */
    public function hidesPrice(): bool
    {
        return $this->show_price === false || $this->billing_enabled === false;
    }

    public function discountedYearlyPrice(): ?float
    {
        if ($this->monthly_price === null) {
            return $this->yearly_price !== null ? (float) $this->yearly_price : null;
        }

        return round((float) $this->monthly_price * 12 * 0.8, 2);
    }

    public function organizations(): HasMany
    {
        return $this->hasMany(Organization::class, 'plan_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'plan_id');
    }

    public function planRequests(): HasMany
    {
        return $this->hasMany(PlanRequest::class, 'plan_id');
    }

    public function addons(): BelongsToMany
    {
        return $this->belongsToMany(Addon::class, 'plan_addons', 'plan_id', 'addon_id')
            ->withPivot(['included_quantity', 'is_included'])
            ->withTimestamps();
    }
}
