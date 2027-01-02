<?php

namespace App\Http\Controllers\Api;

use App\Rules\AustralianPostcode;
use App\Models\CheckoutInvitation;
use App\Models\Addon;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\ServiceCategory;
use App\Models\OrganizationType;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\DynamicIdGeneratorService;
use App\Services\AbnLookupService;
use App\Services\Billing\StripeTaxRateService;
use App\Services\Billing\CheckoutActivationService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;

class CheckoutInvitationController extends Controller
{
    public function checkMobile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile_number' => ['required', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
            'email' => ['nullable', 'email', 'max:150'],
        ]);

        // A returning customer may reuse the details on their own account.
        return response()->json([
            'available' => !User::query()
                ->where('mobile_number', $data['mobile_number'])
                ->when($data['email'] ?? null, fn ($query, $email) => $query->where('email', '!=', $email))
                ->exists(),
        ]);
    }

    public function checkAbn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'abn' => ['required', 'string', 'regex:/^\d{11}$/'],
            'email' => ['nullable', 'email', 'max:150'],
        ]);

        return response()->json([
            'available' => !Organization::query()
                ->where('abn', $data['abn'])
                ->when($data['email'] ?? null, fn ($query, $email) => $query->whereDoesntHave('users', fn ($users) => $users->where('email', $email)))
                ->exists(),
        ]);
    }

    /**
     * Lets the checkout form warn about an incompatible plan before submit.
     */
    public function checkPlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'plan_id' => ['required', 'uuid', 'exists:subscription_plans,id'],
        ]);

        $plan = SubscriptionPlan::query()->findOrFail($data['plan_id']);
        $user = User::query()->where('email', $data['email'])->first();
        $organization = $user?->organization;
        $available = !$organization || $organization->supportsPlan($plan) || $organization->isUnpaidSignup();

        return response()->json([
            'available' => $available,
            'message' => $available ? null : $this->planMismatchMessage($plan),
            'requires_password' => $user !== null && !$this->isSignedInAs($request, $user),
        ]);
    }

    private function isSignedInAs(Request $request, User $user): bool
    {
        return $request->user('sanctum')?->id === $user->id;
    }

    /**
     * Checkout signs the customer in to the business portal, so an existing
     * account may only be used by someone who can prove it is theirs.
     */
    private function authorizeCheckoutAccount(Request $request, string $email, ?string $password): void
    {
        $user = User::query()->where('email', $email)->first();
        if (!$user) {
            return;
        }

        if (!$this->isSignedInAs($request, $user) && (blank($password) || !Hash::check($password, $user->password_hash))) {
            throw ValidationException::withMessages(['password' => 'This email already has a Briksy account. Enter the password for that account, or log in first.']);
        }

        if ($user->hasAnyRole(['super_admin', 'super_admin_employee'])) {
            throw ValidationException::withMessages(['email' => 'Briksy staff accounts cannot be used to buy a plan. Use a different email.']);
        }

        // Checkout makes the buyer the owner (admin) of the business.
        if ($user->organization_id && $user->hasRole('admin_staff') && !$user->hasRole('admin')) {
            throw ValidationException::withMessages(['email' => 'This email belongs to a staff member. Ask your business owner to manage the plan, or use a different email.']);
        }
    }

    private function planMismatchMessage(SubscriptionPlan $plan): string
    {
        return "This email belongs to an existing account with a different business type, so it can't be used for the {$plan->name} plan. Use a different email, or choose a plan that matches your business type.";
    }

    public function direct(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly,annual'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
            'company_name' => ['required', 'string', 'max:200'],
            'service_category_id' => ['nullable', 'uuid', 'exists:service_categories,id'],
            'business_type' => ['required', 'in:organisation,company,solo_trader'],
            'abn_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'address' => ['required', 'string', 'max:255'],
            'state' => ['required', 'string', 'max:50'],
            'postcode' => ['required', new AustralianPostcode],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'addons' => ['nullable', 'array'],
            'addons.*.addon_id' => ['required', 'uuid', 'exists:addons,id'],
            'addons.*.quantity' => ['nullable', 'integer', 'min:1'],
        ]);

        $this->authorizeCheckoutAccount($request, $data['email'], $data['password'] ?? null);

        $plan = SubscriptionPlan::query()->findOrFail($data['plan_id']);
        // Hidden-price and private plans are only sold through a checkout link
        // created by a super admin, which goes straight to payment().
        abort_unless($plan->isVisibleTo(null) && !$plan->hidesPrice(), 422, 'The selected plan is not available for online checkout.');

        $selectedAddons = collect($data['addons'] ?? [])->map(fn (array $addon): array => [
            'addon_id' => $addon['addon_id'],
            'quantity' => max(1, (int) ($addon['quantity'] ?? 1)),
        ])->values();
        $availableAddonIds = Addon::query()->where('is_active', true)->get()
            ->filter(fn (Addon $addon): bool => $addon->isAvailableForPlanFamily($plan->plan_family))
            ->pluck('id');
        if ($selectedAddons->pluck('addon_id')->diff($availableAddonIds)->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'One or more selected add-ons are not available for this plan.'], 422);
        }

        $inquiry = Inquiry::query()->create([
            'reference_no' => app(DynamicIdGeneratorService::class)->generate('inquiries'),
            'subject' => 'Online checkout — ' . $plan->name,
            'message' => 'Checkout started from the public pricing page.',
            'seeker_name' => $data['name'],
            'seeker_email' => $data['email'],
            'seeker_phone' => $data['phone'],
            'company_name' => $data['company_name'],
            'plan_id' => $plan->id,
            'lead_source' => 'pricing',
            'status' => 'payment_pending',
        ]);

        $invitation = CheckoutInvitation::query()->create([
            'inquiry_id' => $inquiry->id,
            'plan_id' => $plan->id,
            'token' => Str::random(96),
            'status' => 'active',
            'billing_cycle' => $data['billing_cycle'] === 'annual' ? 'yearly' : $data['billing_cycle'],
            'addons' => $selectedAddons->all(),
            'expires_at' => now()->addHours(2),
        ]);

        return $this->payment($request, $invitation->token);
    }

    public function inquiry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', 'exists:subscription_plans,id'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
            'company_name' => ['required', 'string', 'max:200'],
            'abn' => ['required', 'string', 'regex:/^\d{11}$/'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        $plan = SubscriptionPlan::query()->findOrFail($data['plan_id']);
        // A pricing-page contact form is a sales lead, not a checkout attempt.
        // It must remain available for checkout-enabled plans as well, because
        // the pricing page's "Talk to Our Team" action can be used before a
        // customer is ready to purchase.
        abort_unless($plan->isVisibleTo(null), 422, 'This plan is no longer available.');
        $user = $request->user('sanctum');
        $inquiry = Inquiry::query()->create([
            'reference_no' => app(DynamicIdGeneratorService::class)->generate('inquiries'),
            'user_id' => $user?->id,
            'organization_id' => $user?->organization_id,
            'subject' => 'Pricing enquiry — ' . $plan->name,
            'message' => $data['message'],
            'seeker_name' => $data['name'],
            'seeker_email' => $data['email'],
            'seeker_phone' => $data['phone'],
            'company_name' => $data['company_name'],
            'abn' => $data['abn'],
            'plan_id' => $plan->id,
            'lead_source' => 'pricing',
            'status' => 'new',
        ]);
        app(NotificationService::class)->notifySuperAdminTeam(
            app(NotificationService::class)->buildPayload(
                'pricing_inquiry_created',
                'New pricing inquiry',
                sprintf('%s submitted an inquiry for the %s plan.', $inquiry->seeker_name, $plan->name),
                Inquiry::class,
                $inquiry->id,
                '/super-admin/pricing-inquiries/' . $inquiry->display_id,
                'high',
                $user?->id,
            ),
            'New Briksy pricing inquiry',
            'Review inquiry'
        );
        return $this->success(['reference_no' => $inquiry->reference_no, 'id' => $inquiry->id], 'Thanks! Our team will contact you shortly.', 201);
    }

    public function show(string $token): JsonResponse
    {
        $invitation = CheckoutInvitation::query()->with(['plan', 'inquiry'])->where('token', $token)->first();
        if (!$invitation) return response()->json(['success' => false, 'message' => 'Checkout link not found.'], 404);
        if ($invitation->status === 'active' && now()->greaterThanOrEqualTo($invitation->expires_at)) {
            $invitation->update(['status' => 'expired']);
        }

        if ($invitation->status === 'used' || $invitation->status === 'paid') {
            return response()->json(['success' => false, 'state' => 'used', 'message' => 'This checkout link has already been used.'], 410);
        }
        if ($invitation->status === 'payment_pending') {
            $stripeSession = null;
            $stripeKey = config('services.stripe.secret');
            if ($stripeKey && $invitation->stripe_checkout_session_id) {
                try {
                    $stripeSession = (new StripeClient($stripeKey))->checkout->sessions->retrieve($invitation->stripe_checkout_session_id);
                } catch (\Throwable) {
                    $stripeSession = null;
                }
            }

            if ($stripeSession?->status === 'open' && $stripeSession?->url) {
                return response()->json([
                    'success' => false,
                    'state' => 'payment_pending',
                    'checkout_url' => $stripeSession->url,
                    'message' => 'Resuming your payment session.',
                ], 409);
            }

            // A pending invitation with no usable Stripe session is safe to
            // retry. This covers interrupted local checkout attempts and
            // expired Stripe sessions without requiring a new invitation.
            $invitation->update(['status' => 'active', 'stripe_checkout_session_id' => null]);
        }
        if ($invitation->status === 'expired' || $invitation->status === 'cancelled') {
            return response()->json(['success' => false, 'state' => 'expired', 'message' => 'This checkout link has expired. Please contact Briksy to request a new checkout link.'], 410);
        }
        if (!$invitation->plan?->is_active) {
            return response()->json(['success' => false, 'message' => 'The selected plan is no longer available.'], 422);
        }

        return $this->success([
            'token' => $invitation->token,
            'expires_at' => $invitation->expires_at?->toISOString(),
            'status' => $invitation->status,
            'plan' => [
                'id' => $invitation->plan->id,
                'name' => $invitation->plan->name,
                'description' => $invitation->plan->description,
                'monthly_price' => (float) ($invitation->plan->monthly_price ?? 0),
                'yearly_price' => $invitation->plan->discountedYearlyPrice(),
                'currency' => $invitation->plan->currency ?? 'AUD',
                'billing_cycle' => $invitation->billing_cycle,
                'features' => $invitation->plan->features ?? [],
            ],
            'customer' => [
                'name' => $invitation->inquiry?->seeker_name,
                'email' => $invitation->inquiry?->seeker_email,
                'phone' => $invitation->inquiry?->seeker_phone,
                'company_name' => $invitation->inquiry?->company_name,
                'abn' => $invitation->inquiry?->abn,
            ],
        ], 'Checkout invitation retrieved successfully.');
    }

    public function payment(Request $request, string $token): JsonResponse
    {
        $invitation = CheckoutInvitation::query()->with(['plan', 'inquiry', 'organization'])->where('token', $token)->first();
        if (!$invitation) return response()->json(['success' => false, 'message' => 'Checkout link not found.'], 404);
        if ($invitation->status === 'active' && now()->greaterThanOrEqualTo($invitation->expires_at)) $invitation->update(['status' => 'expired']);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+61(?:\s?4)(?:\s?\d){8}$/'],
            'company_name' => ['required', 'string', 'max:200'],
            'business_type' => ['nullable', 'in:organisation,company,solo_trader'],
            'service_category_id' => ['nullable', 'uuid', 'exists:service_categories,id'],
            'abn_number' => ['nullable', 'string', 'regex:/^\d{11}$/'],
            'address' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:50'],
            'postcode' => ['nullable', new AustralianPostcode],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ]);
        $this->authorizeCheckoutAccount($request, $data['email'], $data['password'] ?? null);

        $stripeKey = config('services.stripe.secret');
        if (!$stripeKey || !class_exists(StripeClient::class)) return response()->json(['success' => false, 'message' => 'Stripe checkout is not configured.'], 422);
        $plan = $invitation->plan;
        if (!$plan?->is_active || $plan->billing_enabled === false) return response()->json(['success' => false, 'message' => 'The selected plan is no longer available for checkout.'], 422);
        $serviceCategory = null;
        if ($plan->plan_family === 'trades_professional') {
            if (blank($data['service_category_id'] ?? null)) {
                throw ValidationException::withMessages(['service_category_id' => 'Please select the professional category that best describes your business.']);
            }
            $serviceCategory = ServiceCategory::query()->whereKey($data['service_category_id'])->where('is_active', true)->first();
            if (!$serviceCategory) {
                throw ValidationException::withMessages(['service_category_id' => 'The selected professional category is not available.']);
            }
        }

        // Claim the link only once the request is valid, so a customer who
        // corrects a mistake can submit the same link again.
        $claimed = CheckoutInvitation::query()->whereKey($invitation->id)->where('status', 'active')->where('expires_at', '>', now())->update(['status' => 'payment_pending']);
        if ($claimed !== 1) return response()->json(['success' => false, 'message' => $invitation->status === 'expired' ? 'This checkout link has expired. Please contact Briksy to request a new checkout link.' : 'This checkout link is already being processed or has already been used.'], 409);
        $invitation->refresh()->load(['plan', 'inquiry', 'organization']);

        try {
            $result = DB::transaction(function () use ($data, $invitation, $plan, $stripeKey, $serviceCategory): array {
            $user = User::query()->where('email', $data['email'])->first();
            if (!$user) {
                if (blank($data['password'] ?? null)) throw ValidationException::withMessages(['password' => 'A password is required for a new account.']);
                $user = User::query()->create([
                    'name' => $data['name'], 'email' => $data['email'],
                    'password_hash' => $data['password'],
                ]);
            } else {
                $user->update(['name' => $data['name'], 'mobile_number' => $data['phone']]);
            }

            $organization = $user->organization;
            // An abandoned, never paid signup is filled in again from this
            // form, so the customer can change plan or business details.
            $unpaidSignup = $organization?->isUnpaidSignup() ? $organization : null;
            if ($organization && !$unpaidSignup) {
                $organization->loadMissing('organizationType');
                if (!$organization->supportsPlan($plan)) {
                    throw ValidationException::withMessages(['plan_id' => $this->planMismatchMessage($plan)]);
                }
                if ($serviceCategory && $organization->service_category_id && $organization->service_category_id !== $serviceCategory->id) {
                    throw ValidationException::withMessages(['service_category_id' => 'This account is already registered under a different professional category.']);
                }
                if ($serviceCategory && !$organization->service_category_id) {
                    $organization->update(['service_category_id' => $serviceCategory->id]);
                }
            }
            if (!$organization || $unpaidSignup) {
                if (blank($data['business_type']) || blank($data['abn_number'])) {
                    throw ValidationException::withMessages(['business_type' => 'Business type and ABN are required to create a business account.', 'abn_number' => 'ABN is required to create a business account.']);
                }
                $abn = preg_replace('/\s+/', '', $data['abn_number']);
                $verification = app(AbnLookupService::class)->verify($abn, $data['business_type']);
                $typeSlug = match ($plan->plan_family) {
                    // Buyer-agent plans onboard the dedicated Buyer Agents
                    // organisation type. Real Estate agencies use the
                    // separate real-estate admin workflow.
                    'buyers_agent' => 'buyers-agent',
                    'builders' => 'builders',
                    'trades_professional' => 'trades-professionals',
                    // The plan decides the category. business_type only says how
                    // the business is registered (company, sole trader, ...).
                    default => 'real-estate',
                };
                $type = OrganizationType::query()->where('slug', $typeSlug)->first() ?? OrganizationType::query()->firstOrFail();
                $slug = Str::slug($data['company_name']);
                $base = $slug; $suffix = 1;
                while (Organization::query()->where('slug', $slug)->when($unpaidSignup, fn ($query) => $query->whereKeyNot($unpaidSignup->id))->exists()) $slug = $base . '-' . $suffix++;
                $attributes = [
                    'name' => $verification['entityName'] ?: $data['company_name'], 'entity_name' => $verification['entityName'] ?: $data['company_name'], 'slug' => $slug, 'type_id' => $type->id, 'service_category_id' => $serviceCategory?->id,
                    'business_type' => $data['business_type'] ?? 'organisation', 'contact_email' => $data['email'],
                    'contact_phone' => $data['phone'], 'abn' => $abn, 'abn_verified' => true, 'abn_verified_at' => now(),
                    'entity_type' => $verification['entityType'] ?? null, 'entity_status' => $verification['entityStatus'] ?? null, 'gst_registered' => (bool) ($verification['gstRegistered'] ?? false), 'abn_effective_from' => $verification['effectiveFrom'] ?? null, 'abn_raw_response' => $verification['rawResponse'] ?? null,
                    'address' => $data['address'] ?? null, 'state' => $data['state'] ?? null, 'postcode' => $data['postcode'] ?? null,
                    'is_verified' => false, 'subscription_status' => 'inactive', 'ranking_priority' => 1, 'avg_org_rating' => 0,
                ];
                if ($unpaidSignup) {
                    $unpaidSignup->update($attributes);
                    $organization = $unpaidSignup->refresh();
                } else {
                    $organization = Organization::query()->create($attributes);
                }
                $user->update(['organization_id' => $organization->id]);
            }

            $adminRole = Role::query()->firstOrCreate(['name' => 'admin'], ['scope' => 'global', 'is_system' => true]);
            $user->roles()->syncWithoutDetaching([$adminRole->id => ['id' => (string) Str::uuid(), 'organization_id' => $organization->id]]);
            $invitation->update(['user_id' => $user->id, 'organization_id' => $organization->id]);

            $selectedAddons = collect($invitation->addons ?? [])->map(fn (array $addon): array => [
                'addon_id' => $addon['addon_id'],
                'quantity' => max(1, (int) ($addon['quantity'] ?? 1)),
            ])->values();
            $addons = Addon::query()->where('is_active', true)->get()->keyBy('id');
            if ($selectedAddons->pluck('addon_id')->diff($addons->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['addons' => 'One or more selected add-ons are no longer available.']);
            }

            $stripe = new StripeClient($stripeKey);
            $customerId = $organization->stripe_customer_id;
            if (!$customerId) {
                $customerId = $stripe->customers->create(['name' => $organization->name, 'email' => $organization->contact_email, 'metadata' => ['organization_id' => $organization->id]])->id;
                $organization->update(['stripe_customer_id' => $customerId]);
            }
            $cycle = $invitation->billing_cycle === 'yearly' ? 'year' : 'month';
            $amount = $invitation->billing_cycle === 'yearly' ? (float) ($plan->discountedYearlyPrice() ?? $plan->yearly_price ?? 0) : (float) ($plan->monthly_price ?? $plan->price ?? 0);
            $frontend = rtrim((string) env('FRONTEND_APP_URL', env('FRONTEND_URL', config('app.url'))), '/');
            $planAmount = $invitation->billing_cycle === 'yearly' ? (float) ($plan->discountedYearlyPrice() ?? $plan->yearly_price ?? 0) : (float) ($plan->monthly_price ?? $plan->price ?? 0);
            $addonAmount = 0.0;
            $lineItems = [[ 'price_data' => ['currency' => strtolower($plan->currency ?? 'AUD'), 'unit_amount' => (int) round($planAmount * 100), 'product_data' => ['name' => $plan->name], 'recurring' => ['interval' => $invitation->billing_cycle === 'yearly' ? 'year' : 'month']], 'quantity' => 1 ]];
            foreach ($selectedAddons as $selection) {
                $addon = $addons->get($selection['addon_id']);
                $quantity = $selection['quantity'];
                $price = $addon->priceForBillingCycle($invitation->billing_cycle);
                $addonAmount += $price * $quantity;
                $addonItem = ['price_data' => ['currency' => strtolower($plan->currency ?? 'AUD'), 'unit_amount' => (int) round($price * 100), 'product_data' => ['name' => $addon->name]], 'quantity' => $quantity];
                if (in_array($addon->pricing_type, ['monthly', 'yearly'], true)) {
                    $addonItem['price_data']['recurring'] = ['interval' => $invitation->billing_cycle === 'yearly' ? 'year' : 'month'];
                }
                $lineItems[] = $addonItem;
            }
            $amount = $planAmount + $addonAmount;
            // Prices already include GST; the inclusive rate makes Stripe show
            // the GST component on the invoice without changing the total.
            $taxRateIds = app(StripeTaxRateService::class)->inclusiveTaxRateIds($stripe, $plan->currency ?? 'AUD');
            if ($taxRateIds) {
                $lineItems = array_map(fn (array $item): array => [...$item, 'tax_rates' => $taxRateIds], $lineItems);
            }
            $session = $stripe->checkout->sessions->create([
                'mode' => 'subscription', 'customer' => $customerId,
                'line_items' => $lineItems,
                'success_url' => $frontend . '/admin/billing/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $frontend . '/checkout/invite/' . $invitation->token . '?cancelled=1',
                'metadata' => ['organization_id' => $organization->id, 'company_id' => $organization->id, 'plan_id' => $plan->id, 'billing_cycle' => $invitation->billing_cycle, 'checkout_invitation_id' => $invitation->id, 'inquiry_id' => $invitation->inquiry_id, 'addons' => $selectedAddons->toJson(), 'amount' => number_format($amount, 2, '.', ''), 'currency' => strtoupper($plan->currency ?? 'AUD')],
                'subscription_data' => ['metadata' => ['organization_id' => $organization->id, 'company_id' => $organization->id, 'plan_id' => $plan->id, 'billing_cycle' => $invitation->billing_cycle, 'checkout_invitation_id' => $invitation->id, 'inquiry_id' => $invitation->inquiry_id, 'amount' => number_format($amount, 2, '.', '')], ...($taxRateIds ? ['default_tax_rates' => $taxRateIds] : [])],
            ]);
            $invitation->update(['stripe_checkout_session_id' => $session->id]);
            $subscription = app(CheckoutActivationService::class)->recordPending($organization, ['subscription_plan_id' => $plan->id, 'billing_cycle' => $invitation->billing_cycle, 'currency' => $plan->currency ?? 'AUD', 'amount' => $amount, 'stripe_customer_id' => $customerId, 'stripe_checkout_session_id' => $session->id]);
            foreach ($subscription ? $selectedAddons : [] as $selection) {
                $addon = $addons->get($selection['addon_id']);
                $quantity = $selection['quantity'];
                SubscriptionAddon::query()->create(['subscription_id' => $subscription->id, 'addon_id' => $addon->id, 'quantity' => $quantity, 'amount' => $addon->priceForBillingCycle($invitation->billing_cycle) * $quantity, 'billing_cycle' => $invitation->billing_cycle]);
            }
            // The checkout form creates the tenant admin account before it
            // sends the customer to Stripe. Return a short-lived admin API
            // token as part of this HTTPS response so the success redirect
            // can hydrate the newly created admin session.
            $abilities = $user->hasRole('admin') ? ['admin'] : ['admin_staff'];
            $token = $user->createToken('admin-auth', $abilities)->plainTextToken;

            return [
                'checkout_url' => $session->url,
                'session_id' => $session->id,
                'auth' => [
                    'api_token' => $token,
                    'token_type' => 'Bearer',
                    'abilities' => $abilities,
                ],
            ];
            });
        } catch (\Throwable $exception) {
            CheckoutInvitation::query()->whereKey($invitation->id)->where('status', 'payment_pending')->update(['status' => 'active']);

            $databaseMessage = $exception->getMessage();
            if (str_contains($databaseMessage, 'organizations_abn_unique')) {
                throw ValidationException::withMessages([
                    'abn_number' => 'This ABN is already registered with Briksy.',
                ]);
            }
            if (str_contains($databaseMessage, 'users_mobile_number_unique')) {
                throw ValidationException::withMessages([
                    'phone' => 'This mobile number is already registered with Briksy.',
                ]);
            }
            throw $exception;
        }

        return $this->success($result, 'Checkout session created successfully.');
    }
}
