<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Controller;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Services\Webhooks\WebhookDispatcherService;
use App\Services\Billing\AddonCheckoutService;
use App\Services\Billing\CheckoutActivationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;

class StripeWebhookController extends Controller
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly CheckoutActivationService $activation,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $secret = config('services.stripe.webhook_secret');

        if (!$secret) {
            return response()->json(['success' => false, 'message' => 'Stripe webhook secret is not configured.'], 422);
        }
        if (!class_exists(\Stripe\Webhook::class)) {
            return response()->json(['success' => false, 'message' => 'Stripe PHP SDK is not installed.'], 500);
        }

        try {
            $event = \Stripe\Webhook::constructEvent($payload, $sigHeader, $secret);
        } catch (\Throwable $e) {
            Log::warning('Stripe webhook signature verification failed.', [
                'message' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Invalid webhook signature.'], 400);
        }

        $object = $event->data->object;
        $eventType = $event->type;
        $metadata = $this->activation->metadata($object);
        $payloadArray = json_decode($payload, true);
        $organizationId = $metadata['company_id'] ?? $metadata['organization_id'] ?? null;

        // Stripe repeats messages until they are acknowledged.
        if (SubscriptionEvent::query()->where('stripe_event_id', $event->id)->exists()) {
            return response()->json(['success' => true, 'message' => 'Already processed.']);
        }

        DB::transaction(function () use ($event, $eventType, $object, $metadata, $organizationId, $payloadArray): void {
            $subscription = null;
            $stripe = new StripeClient(config('services.stripe.secret'));
            $currency = strtoupper($metadata['currency'] ?? config('services.stripe.currency', 'AUD'));
            $resolvedOrganizationId = $organizationId;

            if (!$resolvedOrganizationId && !empty($object->customer)) {
                $resolvedOrganizationId = Organization::query()->where('stripe_customer_id', $object->customer)->value('id');
            }

            $organization = $resolvedOrganizationId ? Organization::query()->find($resolvedOrganizationId) : null;
            $subscription = $organization?->subscriptions()->first();

            if ($eventType === 'checkout.session.completed') {
                if (($metadata['addon_purchase'] ?? null) === '1' && $organization) {
                    $checkoutSession = $stripe->checkout->sessions->retrieve($object->id, ['expand' => ['payment_intent.payment_method']]);
                    app(AddonCheckoutService::class)->complete($checkoutSession, $organization->fresh(['currentSubscription']), $stripe);
                } elseif ($organization) {
                    $activated = $this->activation->activateSession($organization, $object, $stripe);
                    if ($activated) {
                        $subscription = $activated;
                        $this->dispatchSubscriptionEvent('subscription.created', $subscription, $organization, $event->id);
                    }
                }
            }

            if (in_array($eventType, ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted'], true) && $organization) {
                // Messages can arrive late or out of order, so use what Stripe
                // says now rather than the snapshot inside the message.
                $current = $eventType === 'customer.subscription.deleted' ? $object : $stripe->subscriptions->retrieve($object->id, []);
                $subscription = $this->activation->activate($organization, $current, $metadata, [
                    'payment_status' => match (true) {
                        $eventType === 'customer.subscription.deleted' => 'cancelled',
                        in_array($current->status ?? null, ['active', 'trialing'], true) => 'paid',
                        default => null,
                    },
                ]);
                $this->dispatchSubscriptionEvent(
                    $eventType === 'customer.subscription.deleted' ? 'subscription.cancelled' : 'subscription.updated',
                    $subscription,
                    $organization,
                    $event->id
                );
            }

            if (in_array($eventType, ['invoice.payment_succeeded', 'invoice.payment_failed'], true) && $resolvedOrganizationId) {
                // Newer Stripe API versions moved the subscription under "parent".
                $invoiceSubscriptionId = $object->subscription ?? $object->parent->subscription_details->subscription ?? null;
                if ($organization && $invoiceSubscriptionId && in_array($subscription?->stripe_subscription_id, [null, $invoiceSubscriptionId], true)) {
                    $current = $stripe->subscriptions->retrieve($invoiceSubscriptionId, []);
                    $subscription = $this->activation->activate($organization, $current, $this->activation->metadata($current), [
                        'latest_invoice_id' => $object->id,
                        'payment_status' => $eventType === 'invoice.payment_succeeded' ? 'paid' : 'failed',
                    ]);
                }

                $this->webhookDispatcher->dispatch(
                    $eventType === 'invoice.payment_succeeded' ? 'invoice.paid' : 'invoice.failed',
                    [
                        'subscription_id' => $subscription?->id,
                        'invoice_id' => $object->id,
                        'stripe_subscription_id' => $subscription?->stripe_subscription_id,
                        'status' => $eventType === 'invoice.payment_succeeded' ? 'paid' : 'failed',
                        'amount_paid' => isset($object->amount_paid) ? ((float) $object->amount_paid) / 100 : null,
                        'currency' => strtoupper((string) ($object->currency ?? $currency)),
                    ],
                    Organization::query()->find($resolvedOrganizationId),
                    null,
                    $event->id
                );
            }

            SubscriptionEvent::query()->create([
                'organization_id' => $resolvedOrganizationId,
                'subscription_id' => $subscription?->id,
                'event_type' => $eventType,
                'stripe_event_id' => $event->id,
                'payload' => $payloadArray,
                'status' => 'processed',
            ]);
        });

        Log::info('Stripe webhook processed.', [
            'event_type' => $eventType,
            'organization_id' => $organizationId,
            'stripe_event_id' => $event->id,
        ]);

        return response()->json(['success' => true]);
    }

    private function dispatchSubscriptionEvent(string $name, Subscription $subscription, Organization $organization, string $eventId): void
    {
        $this->webhookDispatcher->dispatch(
            $name,
            [
                'subscription_id' => $subscription->id,
                'stripe_subscription_id' => $subscription->stripe_subscription_id,
                'plan_id' => $subscription->subscription_plan_id,
                'status' => $subscription->status,
                'payment_status' => $subscription->payment_status,
                'billing_cycle' => $subscription->billing_cycle,
            ],
            $organization,
            null,
            $eventId
        );
    }
}
