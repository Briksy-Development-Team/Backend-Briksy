<?php

namespace Tests\Feature;

use App\Models\CheckoutInvitation;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\CheckoutActivationService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripe;
use Tests\Support\UsesMysqlDatabase;
use Tests\TestCase;

class CheckoutActivationTest extends TestCase
{
    use UsesMysqlDatabase;

    private FakeStripe $stripe;

    private Organization $organization;

    private SubscriptionPlan $plan;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = FakeStripe::install();
        $type = OrganizationType::query()->firstOrCreate(['slug' => 'buyers-agent'], ['name' => 'Buyers Agents']);
        $this->plan = $this->makePlan('Enterprise');
        $this->organization = Organization::query()->create([
            'name' => 'Test Buyers', 'slug' => 'test-buyers', 'type_id' => $type->id, 'stripe_customer_id' => 'cus_1',
            'contact_email' => 'owner@example.test', 'ranking_priority' => 1, 'avg_org_rating' => 0,
        ]);
        $this->user = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password_hash' => 'Correct1!', 'organization_id' => $this->organization->id]);
        $role = Role::query()->firstOrCreate(['name' => 'admin'], ['scope' => 'global', 'is_system' => true]);
        $this->user->roles()->attach($role->id, ['id' => (string) Str::uuid(), 'organization_id' => $this->organization->id]);
        $this->pending('cs_1');
    }

    public function test_paid_checkout_activates_the_purchased_plan(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());

        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();

        $this->assertActivated('sub_1');
        $this->assertNotNull($this->organization->currentSubscription->current_period_end);
    }

    public function test_custom_link_checkout_marks_the_invitation_paid(): void
    {
        $invitation = CheckoutInvitation::query()->create(['plan_id' => $this->plan->id, 'organization_id' => $this->organization->id, 'token' => 'tok', 'status' => 'payment_pending', 'billing_cycle' => 'monthly', 'expires_at' => now()->addHour()]);
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata(['checkout_invitation_id' => $invitation->id]));

        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();

        $this->assertActivated('sub_1');
        $this->assertSame('paid', $invitation->fresh()->status);
    }

    public function test_repeated_webhook_is_processed_once(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());
        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();
        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();

        $this->assertActivated('sub_1');
        $this->assertSame(1, SubscriptionEvent::query()->count());
    }

    public function test_out_of_order_subscription_event_keeps_the_plan_active(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());
        $this->webhook('evt_2', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();
        // The "created" snapshot was taken before the payment went through.
        $this->webhook('evt_1', 'customer.subscription.created', [...$this->stripe->objects['sub_1'], 'status' => 'incomplete'])->assertOk();

        $this->assertActivated('sub_1');
    }

    public function test_paid_invoice_alone_activates_the_plan(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());

        $this->webhook('evt_1', 'invoice.payment_succeeded', ['id' => 'in_1', 'object' => 'invoice', 'customer' => 'cus_1', 'subscription' => 'sub_1', 'amount_paid' => 69900, 'currency' => 'aud'])->assertOk();

        $this->assertActivated('sub_1');
    }

    public function test_messages_about_a_replaced_subscription_do_not_change_the_plan(): void
    {
        $old = $this->makePlan('Starter');
        $this->stripe->paidCheckout('cs_old', 'sub_old', [...$this->metadata(), 'plan_id' => $old->id], 1767000000);
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata(), 1767139200);
        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_old'])->assertOk();
        $this->webhook('evt_2', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();
        $this->assertActivated('sub_1');

        $this->webhook('evt_3', 'customer.subscription.updated', $this->stripe->objects['sub_old'])->assertOk();
        $this->webhook('evt_4', 'customer.subscription.deleted', [...$this->stripe->objects['sub_old'], 'status' => 'canceled'])->assertOk();
        $this->webhook('evt_5', 'checkout.session.completed', $this->stripe->objects['cs_old'])->assertOk();

        $this->assertActivated('sub_1');
    }

    public function test_cancelling_the_current_subscription_is_recorded(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());
        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();
        $this->webhook('evt_2', 'customer.subscription.deleted', [...$this->stripe->objects['sub_1'], 'status' => 'canceled'])->assertOk();

        $this->assertSame('canceled', $this->organization->fresh()->subscription_status);
        $this->assertNull($this->organization->fresh()->currentSubscription);
    }

    public function test_opening_a_new_checkout_keeps_the_paid_plan_running(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());
        $this->webhook('evt_1', 'checkout.session.completed', $this->stripe->objects['cs_1'])->assertOk();

        app(CheckoutActivationService::class)->recordPending($this->organization, ['subscription_plan_id' => $this->makePlan('Other')->id, 'stripe_checkout_session_id' => 'cs_2']);

        $this->assertActivated('sub_1');
    }

    public function test_login_after_a_missed_webhook_activates_the_plan_instead_of_a_trial(): void
    {
        $this->stripe->paidCheckout('cs_1', 'sub_1', $this->metadata());

        $this->login()->assertOk();

        $this->assertActivated('sub_1');
        $this->assertNull($this->organization->trial_started_at);
    }

    public function test_login_does_not_start_a_trial_while_stripe_is_unreachable(): void
    {
        $this->stripe->down = true;

        $this->login()->assertOk();

        $this->assertNull($this->organization->fresh()->trial_started_at);
    }

    public function test_login_after_an_abandoned_checkout_still_starts_a_trial(): void
    {
        $this->stripe->objects['cs_1'] = ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'expired', 'metadata' => []];

        $this->login()->assertOk();

        $this->assertNotNull($this->organization->fresh()->trial_started_at);
        $this->assertNull($this->organization->fresh()->plan_id);
    }

    private function assertActivated(string $subscriptionId): void
    {
        $this->organization = $this->organization->fresh();
        $this->assertSame($this->plan->id, $this->organization->plan_id);
        $this->assertSame('active', $this->organization->subscriptionStatus());
        $this->assertSame($subscriptionId, $this->organization->currentSubscription?->stripe_subscription_id);
        $this->assertSame('699.00', $this->organization->currentSubscription->amount);
        $this->assertSame(1, Subscription::query()->where('organization_id', $this->organization->id)->count());
    }

    private function makePlan(string $name): SubscriptionPlan
    {
        return SubscriptionPlan::query()->create(['name' => $name, 'plan_family' => 'buyers_agent', 'price' => 0, 'staff_seat_limit' => 5, 'stripe_price_id' => 'price_'.$name, 'monthly_price' => 699, 'currency' => 'AUD', 'is_active' => true, 'billing_enabled' => true]);
    }

    private function pending(string $session): void
    {
        app(CheckoutActivationService::class)->recordPending($this->organization, ['subscription_plan_id' => $this->plan->id, 'billing_cycle' => 'monthly', 'currency' => 'AUD', 'amount' => 699, 'stripe_checkout_session_id' => $session]);
    }

    /** @return array<string, string> */
    private function metadata(array $extra = []): array
    {
        return ['organization_id' => $this->organization->id, 'company_id' => $this->organization->id, 'plan_id' => $this->plan->id, 'billing_cycle' => 'monthly', 'amount' => '699.00', ...$extra];
    }

    private function login(): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => 'owner@example.test', 'password' => 'Correct1!']);
    }

    private function webhook(string $id, string $type, array $object): TestResponse
    {
        $payload = json_encode(['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $time = time();
        $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, 'whsec_fake');

        return $this->call('POST', '/api/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $payload);
    }
}
