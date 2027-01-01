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
    public function __construct(private readonly StripeTaxRateService $taxRates)
    {
    }

    public function complete(Session $session, Organization $organization, StripeClient $stripe): void
    {
        if (($session->metadata['addon_purchase'] ?? null) !== '1') {
            return;
        }

        // Older add-on Checkout sessions were created without Stripe invoice
        // creation. Generate a paid-out-of-band invoice for those sessions so
        // invoice history is complete, without charging the customer again.
        if (($session->metadata['addon_invoice_enabled'] ?? null) !== '1') {
            $this->ensureLegacyInvoice($session, $organization, $stripe);
        }

        $subscription = $organization->currentSubscription;
        abort_unless($subscription?->status === 'active' && $subscription->stripe_subscription_id, 422, 'An active Stripe subscription is required before purchasing add-ons.');

        $selections = json_decode((string) ($session->metadata['addons'] ?? '[]'), true);
        $selections = collect(is_array($selections) ? $selections : [])->map(fn (array $item): array => [
            'addon_id' => $item['addon_id'],
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            'duration_months' => max(1, min(12, (int) ($item['duration_months'] ?? 1))),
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
            $subscription = $subscription->newQuery()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            if (SubscriptionAddon::query()->where('stripe_checkout_session_id', $session->id)->exists()) {
                return;
            }

            foreach ($selections as $selection) {
                $addon = $addons->get($selection['addon_id']);
                $quantity = $selection['quantity'];
                $pricingType = $addon->pricing_type;
                $durationMonths = $selection['duration_months'];
                $amount = $this->amount($addon, $durationMonths);
                $endsAt = now()->addMonths($durationMonths);

                SubscriptionAddon::query()->create([
                    'subscription_id' => $subscription->id,
                    'addon_id' => $addon->id,
                    'quantity' => $quantity,
                    'amount' => $amount * $quantity,
                    'billing_cycle' => $pricingType === 'one_time' ? 'one_time' : $pricingType,
                    'duration_months' => $durationMonths,
                    'ends_at' => $endsAt,
                    'stripe_price_id' => null,
                    'stripe_checkout_session_id' => $session->id,
                ]);
            }
        });
    }

    private function amount(Addon $addon, int $durationMonths): float
    {
        return (float) match ($addon->pricing_type) {
            'yearly' => (($addon->yearly_price ?? 0) * $durationMonths) / 12,
            'monthly' => ($addon->monthly_price ?? 0) * $durationMonths,
            'one_time' => $addon->one_time_price ?? 0,
            'usage_based' => ($addon->monthly_price ?? $addon->one_time_price ?? 0) * $durationMonths,
            default => 0,
        };
    }

    private function ensureLegacyInvoice(Session $session, Organization $organization, StripeClient $stripe): void
    {
        $customerId = $organization->stripe_customer_id;
        $amount = (int) ($session->amount_total ?? 0);
        $currency = strtolower((string) ($session->currency ?? 'aud'));

        if (!$customerId || $amount <= 0) {
            return;
        }

        $existing = $stripe->invoices->all(['customer' => $customerId, 'limit' => 100]);
        foreach ($existing->data as $invoice) {
            if (($invoice->metadata['checkout_session_id'] ?? null) === $session->id) {
                return;
            }
        }

        $taxRateIds = $this->taxRates->inclusiveTaxRateIds($stripe, $currency);
        $stripe->invoiceItems->create([
            'customer' => $customerId,
            'amount' => $amount,
            'currency' => $currency,
            'description' => 'Briksy add-on purchase',
            ...($taxRateIds ? ['tax_rates' => $taxRateIds] : []),
            'metadata' => ['checkout_session_id' => $session->id],
        ]);

        $invoice = $stripe->invoices->create([
            'customer' => $customerId,
            'collection_method' => 'send_invoice',
            'days_until_due' => 0,
            'auto_advance' => false,
            'metadata' => ['checkout_session_id' => $session->id, 'addon_purchase' => '1'],
        ]);
        $invoice = $stripe->invoices->finalizeInvoice($invoice->id, []);
        $stripe->invoices->pay($invoice->id, ['paid_out_of_band' => true]);
    }
}
