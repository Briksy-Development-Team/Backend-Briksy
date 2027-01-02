<?php

namespace App\Services\Billing;

use App\Models\Addon;
use App\Models\CheckoutInvitation;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Throwable;

/**
 * The one place that turns a Stripe subscription into an active Briksy plan.
 * Used by the webhook, the payment success page and login, so a paid customer
 * is activated whichever of them runs first. Running it again is harmless.
 */
class CheckoutActivationService
{
    private const LIVE = ['active', 'trialing'];

    /**
     * @param object $stripeSubscription the subscription as Stripe reports it now
     * @param array<string, mixed> $metadata metadata of the checkout session or subscription
     * @param array<string, mixed> $extra further subscription columns to save
     * @param bool $replacesCurrent only a newer paid checkout may replace a live subscription
     */
    public function activate(Organization $organization, object $stripeSubscription, array $metadata, array $extra = [], bool $replacesCurrent = false): Subscription
    {
        return DB::transaction(function () use ($organization, $stripeSubscription, $metadata, $extra, $replacesCurrent): Subscription {
            // Serialise the webhook, success page and login for one business.
            $organization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $subscription = Subscription::query()->firstOrNew(['organization_id' => $organization->id]);
            $status = $stripeSubscription->status ?? 'active';
            $live = in_array($status, self::LIVE, true);

            // A late message about a replaced subscription must not change the current one.
            $isOther = $subscription->stripe_subscription_id && $subscription->stripe_subscription_id !== $stripeSubscription->id;
            if ($isOther && in_array($subscription->status, self::LIVE, true) && (!$live || !$replacesCurrent)) {
                return $subscription;
            }

            $item = $stripeSubscription->items->data[0] ?? null;
            $plan = !empty($metadata['plan_id']) ? SubscriptionPlan::query()->find($metadata['plan_id']) : null;
            $planId = $plan?->id ?? $subscription->subscription_plan_id;
            $cycle = $metadata['billing_cycle'] ?? (($item->price->recurring->interval ?? null) === 'year' ? 'yearly' : ($subscription->billing_cycle ?? 'monthly'));
            // Newer Stripe API versions report the period on the item.
            $start = $stripeSubscription->current_period_start ?? $item->current_period_start ?? null;
            $end = $stripeSubscription->current_period_end ?? $item->current_period_end ?? null;

            $subscription->fill([
                'subscription_plan_id' => $planId,
                'billing_cycle' => $cycle === 'annual' ? 'yearly' : $cycle,
                'currency' => strtoupper((string) ($stripeSubscription->currency ?? $metadata['currency'] ?? $subscription->currency ?? 'AUD')),
                'amount' => isset($metadata['amount']) ? (float) $metadata['amount'] : ($subscription->amount ?? ((float) ($item->price->unit_amount ?? 0)) / 100),
                'stripe_customer_id' => $this->id($stripeSubscription->customer ?? null) ?? $subscription->stripe_customer_id,
                'stripe_subscription_id' => $stripeSubscription->id,
                'status' => $status,
                'current_period_start' => $start ? Carbon::createFromTimestamp($start) : $subscription->current_period_start,
                'current_period_end' => $end ? Carbon::createFromTimestamp($end) : $subscription->current_period_end,
                ...array_filter($extra, fn ($value): bool => $value !== null),
            ])->save();

            if ($live && $planId) {
                $organization->forceFill([
                    'plan_id' => $planId,
                    'subscription_status' => $status,
                    'subscription_activated_at' => $organization->subscription_activated_at ?? now(),
                    'stripe_customer_id' => $organization->stripe_customer_id ?? $subscription->stripe_customer_id,
                ])->save();
            } elseif ($organization->plan_id) {
                $organization->forceFill(['subscription_status' => $status])->save();
            }

            return $subscription;
        });
    }

    /** Activate a completed checkout session and mark its invitation as paid. */
    public function activateSession(Organization $organization, object $session, StripeClient $stripe): ?Subscription
    {
        $subscriptionId = $this->id($session->subscription ?? null);
        if (($session->status ?? null) !== 'complete' || !$subscriptionId) {
            return null;
        }

        $metadata = $this->metadata($session);
        $incoming = $stripe->subscriptions->retrieve($subscriptionId, []);
        $current = $organization->subscriptions()->whereIn('status', self::LIVE)->whereNotNull('stripe_subscription_id')->first();
        $replacesCurrent = !$current || $current->stripe_subscription_id === $incoming->id
            || ($stripe->subscriptions->retrieve($current->stripe_subscription_id, [])->created ?? 0) <= ($incoming->created ?? 0);
        $newSession = !$organization->subscriptions()->where('stripe_checkout_session_id', $session->id)->exists();
        $subscription = $this->activate(
            $organization,
            $incoming,
            $metadata,
            [
                'stripe_checkout_session_id' => $session->id,
                'latest_invoice_id' => $this->id($session->invoice ?? null),
                'payment_status' => $session->payment_status ?? 'paid',
            ],
            $replacesCurrent
        );
        // A plan change only replaces the add-ons once it has been paid for.
        if ($newSession && $subscription->stripe_checkout_session_id === $session->id) {
            $this->replaceAddons($subscription, $metadata);
        }
        $this->markInvitationPaid($metadata['checkout_invitation_id'] ?? null, $session);

        return $subscription;
    }

    /**
     * Ask Stripe about a checkout that was started but never confirmed here,
     * for example because the webhook was missed or the customer closed the page.
     *
     * @return bool true when a trial must not be started: the plan is paid for, or Stripe could not be asked
     */
    public function settlePendingCheckout(Organization $organization): bool
    {
        $pending = $organization->subscriptions()
            ->where('status', 'incomplete')
            ->whereNotNull('stripe_checkout_session_id')
            ->latest()
            ->first();
        $key = config('services.stripe.secret');
        if (!$pending || !$key) {
            return false;
        }

        try {
            $stripe = new StripeClient($key);
            $session = $stripe->checkout->sessions->retrieve($pending->stripe_checkout_session_id, []);
            if (($session->status ?? null) === 'expired') {
                // Nothing was paid, and it can no longer be: stop asking.
                $pending->update(['status' => 'incomplete_expired']);

                return false;
            }

            return $this->activateSession($organization, $session, $stripe) !== null;
        } catch (Throwable $throwable) {
            Log::warning('Could not check a pending checkout with Stripe.', [
                'organization_id' => $organization->id,
                'error' => $throwable->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Remember a checkout that has not been paid yet. A business with a live
     * subscription keeps it untouched until the new checkout is paid.
     *
     * @param array<string, mixed> $attributes
     */
    public function recordPending(Organization $organization, array $attributes): ?Subscription
    {
        if ($organization->subscriptions()->whereIn('status', self::LIVE)->exists()) {
            return null;
        }

        $subscription = Subscription::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            [...$attributes, 'status' => 'incomplete', 'payment_status' => 'pending']
        );
        $subscription->addons()->delete();

        return $subscription;
    }

    /** @param array<string, mixed> $metadata */
    private function replaceAddons(Subscription $subscription, array $metadata): void
    {
        $selections = json_decode((string) ($metadata['addons'] ?? '[]'), true);
        $subscription->addons()->delete();
        foreach (is_array($selections) ? $selections : [] as $selection) {
            $addon = Addon::query()->find($selection['addon_id'] ?? null);
            if (!$addon) {
                continue;
            }
            $quantity = max(1, (int) ($selection['quantity'] ?? 1));
            SubscriptionAddon::query()->create([
                'subscription_id' => $subscription->id,
                'addon_id' => $addon->id,
                'quantity' => $quantity,
                'amount' => $addon->priceForBillingCycle($subscription->billing_cycle) * $quantity,
                'billing_cycle' => $subscription->billing_cycle,
            ]);
        }
    }

    public function markInvitationPaid(?string $invitationId, object $session): void
    {
        $invitation = $invitationId ? CheckoutInvitation::query()->find($invitationId) : null;
        if (!$invitation || !in_array($invitation->status, ['active', 'payment_pending', 'paid'], true)) {
            return;
        }

        $invitation->update([
            'status' => 'paid',
            'paid_at' => $invitation->paid_at ?? now(),
            'stripe_checkout_session_id' => $session->id,
            'stripe_payment_intent_id' => $this->id($session->payment_intent ?? null),
        ]);
        if ($invitation->inquiry_id) {
            Inquiry::query()->whereKey($invitation->inquiry_id)->update(['status' => 'paid']);
        }
    }

    /**
     * Stripe objects keep their values behind magic properties, so casting
     * metadata with (array) silently loses every key.
     *
     * @return array<string, mixed>
     */
    public function metadata(object $object): array
    {
        $metadata = $object->metadata ?? null;

        return is_object($metadata) && method_exists($metadata, 'toArray') ? $metadata->toArray() : (array) $metadata;
    }

    private function id(mixed $value): ?string
    {
        return is_object($value) ? ($value->id ?? null) : ($value ?: null);
    }
}
