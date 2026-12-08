<?php

namespace App\Services\Billing;

use App\Models\Addon;
use App\Models\Organization;
use App\Models\SubscriptionAddon;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session;
use Stripe\StripeClient;

class AddonCheckoutService
{
    public function complete(Session $session, Organization $organization, StripeClient $stripe): void
    {
        if (($session->metadata['addon_purchase'] ?? null) !== '1') {
            return;
        }

        $subscription = $organization->currentSubscription;
        abort_unless($subscription?->status === 'active' && $subscription->stripe_subscription_id, 422, 'An active Stripe subscription is required before purchasing add-ons.');

        if (SubscriptionAddon::query()->where('stripe_checkout_session_id', $session->id)->exists()) {
            return;
        }

        $selections = json_decode((string) ($session->metadata['addons'] ?? '[]'), true);
        $selections = collect(is_array($selections) ? $selections : [])->map(fn (array $item): array => [
            'addon_id' => $item['addon_id'],
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
        ]);
        $addons = Addon::query()->whereIn('id', $selections->pluck('addon_id'))->where('is_active', true)->get()->keyBy('id');
        abort_unless($addons->count() === $selections->pluck('addon_id')->unique()->count(), 422, 'One or more add-ons are no longer available.');

        $paymentIntent = $session->payment_intent;
        if (!is_object($paymentIntent) && $paymentIntent) {
            $paymentIntent = $stripe->paymentIntents->retrieve($paymentIntent, ['expand' => ['payment_method']]);
        }
        $paymentMethodId = is_object($paymentIntent) && is_object($paymentIntent->payment_method ?? null)
            ? $paymentIntent->payment_method->id
            : (is_object($paymentIntent) ? ($paymentIntent->payment_method ?? null) : null);

        if ($paymentMethodId) {
            $stripe->subscriptions->update($subscription->stripe_subscription_id, ['default_payment_method' => $paymentMethodId]);
        }

        DB::transaction(function () use ($session, $subscription, $stripe, $selections, $addons): void {
            foreach ($selections as $selection) {
                $addon = $addons->get($selection['addon_id']);
                $quantity = $selection['quantity'];
                $pricingType = $addon->pricing_type;
                $amount = $this->amount($addon);
                $stripePriceId = null;

                if (in_array($pricingType, ['monthly', 'yearly'], true)) {
                    $interval = $pricingType === 'yearly' ? 'year' : 'month';
                    $price = $stripe->prices->create([
                        'currency' => strtolower($addon->currency ?: 'AUD'),
                        'unit_amount' => (int) round($amount * 100),
                        'recurring' => ['interval' => $interval],
                        'product_data' => ['name' => $addon->name],
                    ]);
                    $stripe->subscriptionItems->create([
                        'subscription' => $subscription->stripe_subscription_id,
                        'price' => $price->id,
                        'quantity' => $quantity,
                        'proration_behavior' => 'none',
                    ]);
                    $stripePriceId = $price->id;
                }

                SubscriptionAddon::query()->create([
                    'subscription_id' => $subscription->id,
                    'addon_id' => $addon->id,
                    'quantity' => $quantity,
                    'amount' => $amount * $quantity,
                    'billing_cycle' => $pricingType === 'one_time' ? 'one_time' : $pricingType,
                    'stripe_price_id' => $stripePriceId,
                    'stripe_checkout_session_id' => $session->id,
                ]);
            }
        });
    }

    private function amount(Addon $addon): float
    {
        return (float) match ($addon->pricing_type) {
            'yearly' => $addon->yearly_price ?? 0,
            'monthly' => $addon->monthly_price ?? 0,
            'one_time' => $addon->one_time_price ?? 0,
            default => 0,
        };
    }
}
