<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Addon extends Model
{
    use HasUuids, SoftDeletes;

    /** Add-on features that make no sense for a given plan family. */
    private const EXCLUDED_FEATURES = [
        'trades_professional' => ['property_management', 'property_listings', 'property_map', 'map_view'],
        'builders' => ['service_management'],
        'buyers_agent' => ['service_management'],
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'feature_key',
        'pricing_type',
        'monthly_price',
        'yearly_price',
        'one_time_price',
        'currency',
        'limits',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'yearly_price' => 'decimal:2',
            'one_time_price' => 'decimal:2',
            'limits' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function isAvailableForPlanFamily(?string $planFamily): bool
    {
        $featureKey = str_replace('-', '_', strtolower(trim((string) $this->feature_key)));
        if (in_array($featureKey, self::EXCLUDED_FEATURES[$planFamily] ?? [], true)) {
            return false;
        }

        // Extra property capacity is useless to a service business, whatever
        // feature key the add-on was created with.
        return $planFamily !== 'trades_professional' || !array_key_exists('properties', $this->limits ?? []);
    }

    /**
     * Price charged per billing cycle when bought with a plan. Stripe bills the
     * add-on on the plan's interval, so the amount must cover that whole interval.
     */
    public function priceForBillingCycle(string $billingCycle): float
    {
        if ($this->pricing_type === 'one_time') {
            return (float) ($this->one_time_price ?? 0);
        }

        $monthly = $this->monthly_price !== null ? (float) $this->monthly_price : null;
        $yearly = $this->yearly_price !== null ? (float) $this->yearly_price : null;
        $price = $billingCycle === 'yearly'
            ? ($yearly ?? ($monthly !== null ? $monthly * 12 : null))
            : ($monthly ?? ($yearly !== null ? $yearly / 12 : null));

        return round($price ?? (float) ($this->one_time_price ?? 0), 2);
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(SubscriptionPlan::class, 'plan_addons', 'addon_id', 'plan_id')
            ->withPivot(['included_quantity', 'is_included'])
            ->withTimestamps();
    }

    public function subscriptionAddons(): HasMany
    {
        return $this->hasMany(SubscriptionAddon::class, 'addon_id');
    }
}
