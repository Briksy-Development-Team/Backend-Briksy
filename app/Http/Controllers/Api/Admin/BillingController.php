<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Controllers\Api\Concerns\AppliesOrganizationScope;
use App\Http\Requests\Api\Admin\BillingCheckoutRequest;
use App\Http\Resources\SuperAdmin\AddonResource;
use App\Http\Resources\SuperAdmin\SubscriptionPlanResource;
use App\Http\Resources\SuperAdmin\SubscriptionResource;
use App\Models\Addon;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionEvent;
use App\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Customer;
use Stripe\Price;
use Stripe\Product;
use Stripe\StripeClient;
use App\Services\Webhooks\WebhookDispatcherService;
use App\Support\Business\PlanCapabilityResolver;
use App\Services\Billing\AddonCheckoutService;

class BillingController extends Controller
{
    use AppliesOrganizationScope;

    public function __construct(private readonly PlanCapabilityResolver $planCapabilities)
    {
    }

    public function currentSubscription(Request $request): JsonResponse
    {
        $organization = $this->organization($request);
        $subscription = $organization->currentSubscription?->loadMissing(['organization', 'plan', 'addons.addon']);
        $payload = $this->subscriptionPayload($subscription);

        // Keep the latest invoice link available from Billing after the one-time
        // checkout success screen has been left.
        if ($payload && $subscription?->latest_invoice_id && config('services.stripe.secret') && class_exists(StripeClient::class)) {
            try {
                $invoice = (new StripeClient(config('services.stripe.secret')))
                    ->invoices
                    ->retrieve($subscription->latest_invoice_id, []);
                $payload['invoice_download_url'] = $invoice->invoice_pdf ?? $invoice->hosted_invoice_url ?? null;
            } catch (\Throwable $exception) {
                Log::warning('Unable to retrieve latest Stripe invoice link.', [
                    'organization_id' => $organization->id,
                    'invoice_id' => $subscription->latest_invoice_id,
                    'message' => $exception->getMessage(),
                ]);
                $payload['invoice_download_url'] = null;
            }
        }

        return $this->success([
            'subscription' => $payload,
            'entitlements' => $this->planCapabilities->resolved($request->user()),
        ], 'Current subscription retrieved successfully.');
    }

    public function plans(Request $request): JsonResponse
    {
        $planFamily = $this->planCapabilities->planFamily($request->user());
        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->when($planFamily, fn ($query) => $query->where('plan_family', $planFamily))
            ->when(!$planFamily, fn ($query) => $query->whereRaw('1 = 0'))
            ->with(['addons' => fn ($query) => $query->where('is_active', true)])
            ->orderByDesc('popular')
            ->orderBy('ranking_priority')
            ->get();

        return $this->success([
            'plans' => SubscriptionPlanResource::collection($plans)->resolve(),
        ], 'Billing plans retrieved successfully.');
    }

    public function addons(Request $request): JsonResponse
    {
        $category = $this->planCapabilities->category($request->user());
        $addons = Addon::query()
            ->where('is_active', true)
            ->when($category === 'trades-professionals', fn ($query) => $query->where('feature_key', '!=', 'property_management'))
            ->when($this->planCapabilities->isAgent($request->user()) || $category === 'builders', fn ($query) => $query->where('feature_key', '!=', 'service_management'))
            ->orderBy('sort_order')
            ->get();

        return $this->success([
            'addons' => AddonResource::collection($addons)->resolve(),
        ], 'Available add-ons retrieved successfully.');
    }

    public function purchaseAddons(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'addons' => ['required', 'array', 'min:1'],
            'addons.*.addon_id' => ['required', 'uuid', 'exists:addons,id'],
            'addons.*.quantity' => ['nullable', 'integer', 'min:1'],
            'addons.*.duration_months' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $organization = $this->organization($request);
        $subscription = $organization->currentSubscription;
        abort_unless($subscription?->status === 'active', 422, 'An active subscription is required before purchasing add-ons.');

        $selected = collect($validated['addons'])->map(fn (array $item): array => [
            'addon_id' => $item['addon_id'],
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            'duration_months' => max(1, min(12, (int) ($item['duration_months'] ?? 1))),
        ]);
        $addons = Addon::query()->whereIn('id', $selected->pluck('addon_id'))->where('is_active', true)->get()->keyBy('id');
        if ($addons->count() !== $selected->pluck('addon_id')->unique()->count()) {
            return response()->json(['success' => false, 'message' => 'One or more selected add-ons are unavailable.'], 422);
        }

        $pricedSelections = $selected->map(fn (array $item): array => [
            ...$item,
            'amount' => $this->standaloneAddonAmount($addons->get($item['addon_id']), $item['duration_months']),
        ]);
        if ($pricedSelections->contains(fn (array $item): bool => $item['amount'] === null)) {
            return response()->json(['success' => false, 'message' => 'One or more selected add-ons do not have a configured price.'], 422);
        }
        if ($pricedSelections->every(fn (array $item): bool => $item['amount'] !== null && (float) $item['amount'] === 0.0)) {
            DB::transaction(function () use ($organization, $subscription, $pricedSelections, $addons): void {
                $lockedSubscription = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
                foreach ($pricedSelections as $selection) {
                    $addon = $addons->get($selection['addon_id']);
                    $alreadyActive = $lockedSubscription->addons()->where('addon_id', $addon->id)->get()
                        ->contains(fn (SubscriptionAddon $item): bool => $item->isCurrentlyActive());
                    if ($alreadyActive) {
                        continue;
                    }
                    $lockedSubscription->addons()->create([
                        'addon_id' => $addon->id,
                        'quantity' => $selection['quantity'],
                        'amount' => 0,
                        'billing_cycle' => 'one_time',
                        'duration_months' => $selection['duration_months'],
                        'ends_at' => now()->addMonths($selection['duration_months']),
                    ]);
                }
            });

            return $this->success(['checkout_url' => null, 'checkout_session_id' => null], 'Free add-ons activated successfully.');
        }

        $stripeKey = config('services.stripe.secret');
        if (!$stripeKey || !class_exists(StripeClient::class)) {
            return response()->json(['success' => false, 'message' => 'Stripe is not configured.'], 422);
        }

        abort_unless($subscription->stripe_subscription_id, 422, 'Your subscription is not ready for add-on changes yet.');

        $stripe = new StripeClient($stripeKey);
        $customerId = $organization->stripe_customer_id ?: $subscription->stripe_customer_id;
        if (!$customerId) {
            $customer = $stripe->customers->create(['name' => $organization->name, 'email' => $organization->contact_email, 'metadata' => ['organization_id' => $organization->id]]);
            $customerId = $customer->id;
            $organization->update(['stripe_customer_id' => $customerId]);
        }

        $lineItems = $pricedSelections->filter(fn (array $item): bool => (float) ($item['amount'] ?? 0) > 0)->map(function (array $item) use ($addons): array {
            $addon = $addons[$item['addon_id']];
            $amount = $item['amount'];
            abort_unless($amount !== null && (float) $amount > 0, 422, "Add-on {$addon->name} does not have a purchasable price.");
            return ['price_data' => ['currency' => strtolower($addon->currency ?: 'AUD'), 'unit_amount' => (int) round((float) $amount * 100), 'product_data' => ['name' => $addon->name]], 'quantity' => $item['quantity']];
        })->values()->all();

        $session = $stripe->checkout->sessions->create([
            'mode' => 'payment',
            'customer' => $customerId,
            'line_items' => $lineItems,
            // Standalone add-on purchases must create a Stripe invoice too;
            // otherwise they are paid Checkout sessions but never appear in
            // the organization's invoice history.
            'invoice_creation' => ['enabled' => true],
            'payment_intent_data' => ['setup_future_usage' => 'off_session'],
            'success_url' => config('services.stripe.success_url'),
            'cancel_url' => config('services.stripe.cancel_url'),
            'metadata' => [
                'organization_id' => $organization->id,
                'addon_purchase' => '1',
                'addon_invoice_enabled' => '1',
                'addons' => $selected->toJson(),
                'currency' => strtoupper((string) ($addons->first()->currency ?? config('services.stripe.currency', 'AUD'))),
            ],
        ]);

        return $this->success(['checkout_url' => $session->url, 'checkout_session_id' => $session->id], 'Add-on checkout session created successfully.');
    }

    public function checkout(BillingCheckoutRequest $request): JsonResponse
    {
        $organization = $this->organization($request);
        $validated = $request->validated();
        $planFamily = $this->planCapabilities->planFamily($request->user());
        $plan = SubscriptionPlan::query()
            ->with(['addons' => fn ($query) => $query->where('is_active', true)])
            ->where('plan_family', $planFamily)
            ->findOrFail($validated['plan_id']);

        if (!$plan->is_active) {
            return response()->json(['success' => false, 'message' => 'Selected plan is inactive.'], 422);
        }
        if ($plan->billing_enabled === false) {
            return response()->json(['success' => false, 'message' => 'Selected plan does not support billing checkout.'], 422);
        }

        $billingCycle = $this->normalizeBillingCycle($validated['billing_cycle']);
        $selectedAddons = $this->normalizeSelectedAddons($validated);
        $previousSubscription = $organization->subscriptions()
            ->with('addons.addon')
            ->latest()
            ->first();
        $previousRecurringAddons = $previousSubscription?->addons
            ->filter(fn (SubscriptionAddon $addon): bool => $addon->isCurrentlyActive() && in_array($addon->billing_cycle, ['monthly', 'yearly'], true))
            ->map(fn (SubscriptionAddon $addon): array => [
                'addon_id' => $addon->addon_id,
                'quantity' => (int) $addon->quantity,
            ]) ?? collect();
        $selectedAddons = $previousRecurringAddons
            ->concat($selectedAddons)
            ->unique('addon_id')
            ->values();
        $addonIds = $selectedAddons->pluck('addon_id')->unique()->values()->all();
        $addons = Addon::query()->whereIn('id', $addonIds)->where('is_active', true)->get()->keyBy('id');
        if ($addons->count() !== count($addonIds)) {
            return response()->json(['success' => false, 'message' => 'One or more selected add-ons are invalid or inactive.'], 422);
        }

        $currency = $plan->currency ?? config('services.stripe.currency', 'AUD');
        $taxRate = round((float) (PlatformSetting::query()->where('key', 'tax_rate')->value('value') ?? 0), 4);
        if ($taxRate < 0 || $taxRate > 100) {
            return response()->json(['success' => false, 'message' => 'The configured platform tax rate must be between 0 and 100.'], 422);
        }
        $planAmount = $this->planAmount($plan, $billingCycle);
        $addonAmount = 0.0;
        $lineItems = [];

        $lineItemTaxRates = [];
        $lineItems[] = [
            'price_data' => [
                'currency' => strtolower($currency),
                'unit_amount' => (int) round($planAmount * 100),
                'product_data' => ['name' => $plan->name],
                'recurring' => ['interval' => $billingCycle === 'yearly' ? 'year' : 'month'],
            ],
            'quantity' => 1,
        ];

        foreach ($selectedAddons as $selection) {
            $addon = $addons->get($selection['addon_id']);
            if (!$addon) {
                continue;
            }

            $quantity = max(1, (int) ($selection['quantity'] ?? 1));
            $price = $this->addonAmount($addon, $billingCycle);
            $addonAmount += $price * $quantity;

            $addonItem = [
                'price_data' => [
                    'currency' => strtolower($currency),
                    'unit_amount' => (int) round($price * 100),
                    'product_data' => ['name' => $addon->name],
                ],
                'quantity' => $quantity,
            ];

            if (in_array($addon->pricing_type, ['monthly', 'yearly'], true)) {
                $addonItem['price_data']['recurring'] = ['interval' => $billingCycle === 'yearly' ? 'year' : 'month'];
            }

            $lineItems[] = $addonItem;
        }

        $amount = $planAmount + $addonAmount;

        $stripeKey = config('services.stripe.secret');
        if (!$stripeKey) {
            return response()->json(['success' => false, 'message' => 'Stripe secret is not configured.'], 422);
        }
        if (!class_exists(StripeClient::class)) {
            return response()->json(['success' => false, 'message' => 'Stripe PHP SDK is not installed. Run composer install to enable checkout.'], 500);
        }

        $stripe = new StripeClient($stripeKey);
        if ($taxRate > 0) {
            $taxRateId = $this->getOrCreateInclusiveTaxRate($stripe, $taxRate, strtoupper($currency));
            $lineItemTaxRates = [$taxRateId];
            foreach ($lineItems as &$lineItem) {
                $lineItem['tax_rates'] = $lineItemTaxRates;
            }
            unset($lineItem);
        }

        $customerId = $organization->stripe_customer_id;

        if (!$customerId) {
            $customer = $stripe->customers->create([
                'name' => $organization->name,
                'email' => $organization->contact_email,
                'metadata' => [
                    'organization_id' => $organization->id,
                ],
            ]);
            $customerId = $customer->id;
            $organization->update(['stripe_customer_id' => $customerId]);
        }

        $session = $stripe->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $customerId,
            'line_items' => $lineItems,
            'success_url' => config('services.stripe.success_url'),
            'cancel_url' => config('services.stripe.cancel_url'),
            'metadata' => [
                'company_id' => $organization->id,
                'organization_id' => $organization->id,
                'plan_id' => $plan->id,
                'billing_cycle' => $billingCycle,
                'addons' => $selectedAddons->toJson(),
                'selected_addons' => $selectedAddons->toJson(),
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => strtoupper($currency),
            ],
            'subscription_data' => [
                'metadata' => [
                    'company_id' => $organization->id,
                    'organization_id' => $organization->id,
                    'plan_id' => $plan->id,
                    'billing_cycle' => $billingCycle,
                    'addons' => $selectedAddons->toJson(),
                    'selected_addons' => $selectedAddons->toJson(),
                    'amount' => number_format($amount, 2, '.', ''),
                    'currency' => strtoupper($currency),
                ],
                ...($lineItemTaxRates ? ['default_tax_rates' => $lineItemTaxRates] : []),
            ],
        ]);

        DB::transaction(function () use ($organization, $plan, $billingCycle, $session, $customerId, $planAmount, $addonAmount, $addons, $selectedAddons, $currency, $amount): void {
            $subscription = Subscription::query()->updateOrCreate(
                ['organization_id' => $organization->id],
                [
                    'subscription_plan_id' => $plan->id,
                    'billing_cycle' => $billingCycle,
                    'currency' => $currency,
                    'amount' => $amount,
                    'stripe_customer_id' => $customerId,
                    'stripe_checkout_session_id' => $session->id,
                    'status' => 'incomplete',
                    'payment_status' => 'pending',
                ]
            );

            $subscription->addons()->delete();

            foreach ($selectedAddons as $selection) {
                $addon = $addons->get($selection['addon_id']);
                if (!$addon) {
                    continue;
                }

                $quantity = max(1, (int) ($selection['quantity'] ?? 1));
                $addonAmountForSelection = $this->addonAmount($addon, $billingCycle);

                SubscriptionAddon::query()->create([
                    'subscription_id' => $subscription->id,
                    'addon_id' => $addon->id,
                    'quantity' => $quantity,
                    'amount' => $addonAmountForSelection * $quantity,
                    'billing_cycle' => $billingCycle,
                    'stripe_price_id' => null,
                ]);
            }
        });

        app(WebhookDispatcherService::class)->dispatch(
            'subscription.created',
            [
                'subscription_id' => $session->subscription ?? null,
                'checkout_session_id' => $session->id,
                'plan_id' => $plan->id,
                'billing_cycle' => $billingCycle,
                'amount' => $amount,
                'status' => 'pending',
            ],
            $organization,
            $request->user(),
            $session->id
        );

        return $this->success([
            'checkout_session_id' => $session->id,
            'checkout_url' => $session->url,
        ], 'Checkout session created successfully.');
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $organization = $this->organization($request);
        $subscriptions = Subscription::query()
            ->where('organization_id', $organization->id)
            ->with(['organization', 'plan', 'addons.addon'])
            ->latest()
            ->get();

        return $this->success([
            'subscriptions' => SubscriptionResource::collection($subscriptions)->resolve(),
        ], 'Subscription history retrieved successfully.');
    }

    public function invoices(Request $request): JsonResponse
    {
        $organization = $this->organization($request);
        $subscription = $organization->currentSubscription;
        $customerId = $organization->stripe_customer_id ?: $subscription?->stripe_customer_id;

        if (!$customerId || !config('services.stripe.secret') || !class_exists(StripeClient::class)) {
            return $this->success(['invoices' => []], 'Invoice history retrieved successfully.');
        }

        try {
            $stripe = new StripeClient(config('services.stripe.secret'));

            // Backfill invoice records for legacy add-on payments the first
            // time invoice history is opened. The checkout session metadata
            // makes this idempotent and no second payment is created.
            $legacySessionIds = $subscription
                ? $subscription->addons()
                    ->whereNotNull('stripe_checkout_session_id')
                    ->pluck('stripe_checkout_session_id')
                    ->unique()
                    ->values()
                : collect();
            foreach ($legacySessionIds as $sessionId) {
                $session = $stripe->checkout->sessions->retrieve($sessionId, [
                    'expand' => ['payment_intent.payment_method'],
                ]);
                if ($session->status === 'complete' && data_get($session->metadata, 'addon_purchase') === '1') {
                    app(AddonCheckoutService::class)->complete($session, $organization->fresh(['currentSubscription']), $stripe);
                }
            }

            $invoices = $stripe->invoices->all([
                'customer' => $customerId,
                'limit' => 100,
            ]);

            return $this->success([
                'invoices' => collect($invoices->data)->map(fn ($invoice): array => [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'status' => $invoice->status,
                    'currency' => strtoupper((string) ($invoice->currency ?? 'AUD')),
                    'subtotal' => ((float) ($invoice->subtotal ?? 0)) / 100,
                    'total' => ((float) ($invoice->total ?? 0)) / 100,
                    'amount_paid' => ((float) ($invoice->amount_paid ?? 0)) / 100,
                    'created_at' => isset($invoice->created) ? Carbon::createFromTimestamp($invoice->created)->toISOString() : null,
                    'period_start' => isset($invoice->period_start) ? Carbon::createFromTimestamp($invoice->period_start)->toISOString() : null,
                    'period_end' => isset($invoice->period_end) ? Carbon::createFromTimestamp($invoice->period_end)->toISOString() : null,
                    'invoice_pdf' => $invoice->invoice_pdf,
                    'hosted_invoice_url' => $invoice->hosted_invoice_url,
                    'member_since' => $organization->created_at?->toISOString(),
                ])->values()->all(),
            ], 'Invoice history retrieved successfully.');
        } catch (\Throwable $exception) {
            Log::warning('Unable to retrieve invoice history.', [
                'organization_id' => $organization->id,
                'customer_id' => $customerId,
                'message' => $exception->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => 'Unable to retrieve invoice history.'], 502);
        }
    }

    public function verifyCheckoutSession(Request $request, string $checkoutSessionId): JsonResponse
    {
        $organization = $this->organization($request);
        $stripeKey = config('services.stripe.secret');

        if (!$stripeKey) {
            return response()->json(['success' => false, 'message' => 'Stripe secret is not configured.'], 422);
        }
        if (!class_exists(StripeClient::class)) {
            return response()->json(['success' => false, 'message' => 'Stripe PHP SDK is not installed.'], 500);
        }

        $stripe = new StripeClient($stripeKey);
        Log::info('Stripe checkout verification started.', [
            'organization_id' => $organization->id,
            'checkout_session_id' => $checkoutSessionId,
            'user_id' => $request->user()?->id,
        ]);
        $checkoutSession = $stripe->checkout->sessions->retrieve($checkoutSessionId, [
            'expand' => ['subscription', 'payment_intent.payment_method'],
        ]);

        if ($checkoutSession->status === 'complete' && data_get($checkoutSession->metadata, 'addon_purchase') === '1') {
            abort_unless($checkoutSession->customer === $organization->stripe_customer_id, 403, 'This checkout session does not belong to your organization.');
            app(AddonCheckoutService::class)->complete($checkoutSession, $organization->fresh(['currentSubscription']), $stripe);
            $organization->load(['plan', 'currentSubscription']);
            $paymentIntent = is_object($checkoutSession->payment_intent) ? $checkoutSession->payment_intent : null;
            $paymentMethod = is_object($paymentIntent?->payment_method ?? null) ? $paymentIntent->payment_method : null;
            $paymentMethodLabel = collect([
                strtoupper((string) ($paymentMethod?->brand ?? $paymentMethod?->type ?? '')),
                $paymentMethod?->last4,
            ])->filter()->join(' • ') ?: null;

            return $this->success([
                'checkout_session_id' => $checkoutSessionId,
                'checkout_status' => $checkoutSession->status,
                'payment_status' => $checkoutSession->payment_status ?? null,
                'subscription' => $this->subscriptionPayload($organization->currentSubscription?->loadMissing(['organization', 'plan', 'addons.addon'])),
                'entitlements' => $this->planCapabilities->resolved($request->user()),
                'stripe_details' => [
                    'customer_id' => $checkoutSession->customer,
                    'payment_method' => $paymentMethodLabel,
                    'transaction_timestamp' => isset($paymentIntent?->created)
                        ? Carbon::createFromTimestamp($paymentIntent->created)->toISOString()
                        : null,
                ],
            ], 'Add-on checkout session verified successfully.');
        }

        $subscription = null;
        $stripeSubscription = null;
        $latestInvoice = null;
        $paymentIntent = null;
        $paymentMethodLabel = null;

        if ($checkoutSession->customer) {
            $subscription = Subscription::query()
                ->where('organization_id', $organization->id)
                ->where('stripe_checkout_session_id', $checkoutSessionId)
                ->first();
        }

        if ($checkoutSession->status === 'complete' && $checkoutSession->subscription) {
            $stripeSubscriptionId = is_object($checkoutSession->subscription)
                ? ($checkoutSession->subscription->id ?? null)
                : $checkoutSession->subscription;
            $stripeSubscription = $stripeSubscriptionId
                ? $stripe->subscriptions->retrieve($stripeSubscriptionId, [
                    'expand' => ['latest_invoice.payment_intent.payment_method'],
                ])
                : null;

            $planId = data_get($checkoutSession->metadata, 'plan_id');
            $billingCycle = $this->normalizeBillingCycle((string) data_get($checkoutSession->metadata, 'billing_cycle', 'monthly'));
            $amount = data_get($checkoutSession->metadata, 'amount');
            $amount = $amount !== null ? (float) $amount : ((float) ($stripeSubscription?->items->data[0]->price->unit_amount ?? 0)) / 100;
            $currency = strtoupper((string) data_get($checkoutSession->metadata, 'currency', $stripeSubscription?->currency ?? config('services.stripe.currency', 'AUD')));
            $plan = $planId ? SubscriptionPlan::query()->find($planId) : null;
            $latestInvoice = $stripeSubscription?->latest_invoice ?? null;
            $paymentIntent = is_object($latestInvoice) ? ($latestInvoice->payment_intent ?? null) : null;
            $paymentMethod = is_object($paymentIntent) ? ($paymentIntent->payment_method ?? null) : null;
            if (is_object($paymentMethod)) {
                $paymentMethodLabel = collect([
                    strtoupper((string) ($paymentMethod->brand ?? $paymentMethod->type ?? '')),
                    $paymentMethod->last4 ?? null,
                ])->filter()->join(' • ');
            }

            $subscription = Subscription::query()->updateOrCreate(
                ['organization_id' => $organization->id],
                [
                    'subscription_plan_id' => $plan?->id ?? $subscription?->subscription_plan_id,
                    'billing_cycle' => $billingCycle,
                    'currency' => $currency,
                    'amount' => $amount,
                    'stripe_customer_id' => $checkoutSession->customer,
                    'stripe_subscription_id' => $stripeSubscription?->id ?? null,
                    'stripe_checkout_session_id' => $checkoutSessionId,
                    'latest_invoice_id' => is_object($latestInvoice)
                        ? ($latestInvoice->id ?? null)
                        : ($latestInvoice ?? $checkoutSession->invoice ?? null),
                    'status' => $stripeSubscription?->status ?? 'active',
                    'payment_status' => $checkoutSession->payment_status ?? 'paid',
                    'current_period_start' => isset($stripeSubscription?->current_period_start) ? Carbon::createFromTimestamp($stripeSubscription->current_period_start) : null,
                    'current_period_end' => isset($stripeSubscription?->current_period_end) ? Carbon::createFromTimestamp($stripeSubscription->current_period_end) : null,
                ]
            );

            if ($plan && in_array($subscription->status, ['active', 'trialing'], true)) {
                $organization->update([
                    'plan_id' => $plan->id,
                    'subscription_status' => $subscription->status,
                    'subscription_activated_at' => now(),
                ]);
            }
        }

        $organization->load(['plan', 'currentSubscription']);
        $request->user()?->setRelation('organization', $organization);

        return $this->success([
                'checkout_session_id' => $checkoutSessionId,
                'checkout_status' => $checkoutSession->status,
                'payment_status' => $checkoutSession->payment_status ?? null,
                'subscription' => $this->subscriptionPayload($organization->currentSubscription?->loadMissing(['organization', 'plan', 'addons.addon'])),
                'entitlements' => $this->planCapabilities->resolved($request->user()),
                'stripe_details' => [
                    'subscription_id' => $subscription?->stripe_subscription_id ?? ($stripeSubscription?->id ?? null),
                    'customer_id' => $subscription?->stripe_customer_id ?? ($checkoutSession->customer ?? null),
                    'invoice_id' => $subscription?->latest_invoice_id ?? (is_object($latestInvoice) ? ($latestInvoice->id ?? null) : $latestInvoice),
                    'invoice_download_url' => is_object($latestInvoice) ? ($latestInvoice->invoice_pdf ?? null) : null,
                    'payment_method' => $paymentMethodLabel,
                    'transaction_timestamp' => is_object($paymentIntent) ? ($paymentIntent->created ? Carbon::createFromTimestamp($paymentIntent->created)->toISOString() : null) : null,
                ],
            ], 'Checkout session verified successfully.');
        }

    private function organization(Request $request): Organization
    {
        $organization = $request->user()?->organization;
        abort_unless($organization, 403, 'Admin account is not assigned to an organization.');

        return $organization;
    }

    private function subscriptionPayload(?Subscription $subscription): ?array
    {
        if (!$subscription) {
            return null;
        }

        return SubscriptionResource::make($subscription)->resolve();
    }

    private function getOrCreateInclusiveTaxRate(StripeClient $stripe, float $percentage, string $currency): string
    {
        $rateKey = sprintf('%s:%.4f', $currency, $percentage);
        $existingRates = $stripe->taxRates->all([
            'active' => true,
            'inclusive' => true,
            'limit' => 100,
        ]);

        foreach ($existingRates->data as $taxRate) {
            if (data_get($taxRate->metadata ?? [], 'briksy_platform_rate') === $rateKey) {
                return $taxRate->id;
            }
        }

        $payload = [
            'display_name' => $currency === 'AUD' ? 'GST' : 'Tax',
            'description' => sprintf('Briksy platform tax rate %s%% (%s)', $percentage, $currency),
            'inclusive' => true,
            'percentage' => $percentage,
            'metadata' => ['briksy_platform_rate' => $rateKey],
        ];

        if ($currency === 'AUD') {
            $payload['country'] = 'AU';
        }

        return $stripe->taxRates->create($payload)->id;
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{addon_id: string, quantity: int}>
     */
    private function normalizeSelectedAddons(array $validated)
    {
        if (!empty($validated['addons']) && is_array($validated['addons'])) {
            return collect($validated['addons'])
                ->map(fn (array $addon): array => [
                    'addon_id' => $addon['addon_id'],
                    'quantity' => max(1, (int) ($addon['quantity'] ?? 1)),
                ])
                ->values();
        }

        $addonIds = collect($validated['addon_ids'] ?? [])->values();
        $quantities = $validated['quantities'] ?? [];

        return $addonIds->map(fn (string $addonId): array => [
            'addon_id' => $addonId,
            'quantity' => max(1, (int) ($quantities[$addonId] ?? 1)),
        ]);
    }

    private function normalizeBillingCycle(string $billingCycle): string
    {
        return $billingCycle === 'annual' ? 'yearly' : $billingCycle;
    }

    private function planAmount(SubscriptionPlan $plan, string $billingCycle): float
    {
        return (float) ($billingCycle === 'yearly'
            ? ($plan->discountedYearlyPrice() ?? $plan->monthly_price ?? 0)
            : ($plan->monthly_price ?? 0));
    }

    private function addonAmount(Addon $addon, string $billingCycle): float
    {
        return (float) match ($addon->pricing_type) {
            'yearly' => $addon->yearly_price ?? $addon->monthly_price ?? $addon->one_time_price ?? 0,
            'monthly' => $addon->monthly_price ?? $addon->one_time_price ?? 0,
            'one_time' => $addon->one_time_price ?? 0,
            default => $billingCycle === 'yearly'
                ? ($addon->yearly_price ?? $addon->monthly_price ?? $addon->one_time_price ?? 0)
                : ($addon->monthly_price ?? $addon->one_time_price ?? 0),
        };
    }

    private function standaloneAddonAmount(Addon $addon, int $durationMonths): ?float
    {
        return match ($addon->pricing_type) {
            'monthly' => $addon->monthly_price !== null ? (float) $addon->monthly_price * $durationMonths : null,
            'yearly' => $addon->yearly_price !== null ? (float) $addon->yearly_price * $durationMonths / 12 : null,
            'one_time' => $addon->one_time_price !== null ? (float) $addon->one_time_price : null,
            'usage_based' => $addon->monthly_price !== null ? (float) $addon->monthly_price * $durationMonths : $addon->one_time_price,
            default => null,
        };
    }
}
