<?php

namespace Tests\Feature;

use App\Http\Resources\SuperAdmin\SubscriptionResource;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use App\Services\Billing\StripeTaxRateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;
use Tests\TestCase;

class SubscriptionBillingDisplayTest extends TestCase
{
    public function test_yearly_subscription_exposes_full_amount_and_rounded_monthly_rate(): void
    {
        $subscription = new Subscription(['billing_cycle' => 'yearly', 'amount' => 4780.80, 'status' => 'active']);
        $subscription->setRelation('plan', null);

        $payload = (new SubscriptionResource($subscription))->toArray(new Request());

        $this->assertSame(4780.80, $payload['amount']);
        $this->assertSame('yearly', $payload['billing_cycle']);
        $this->assertSame(398.4, $payload['monthly_rate']);
    }

    public function test_inclusive_gst_rate_is_created_from_the_platform_setting(): void
    {
        // Only this table is needed; the full migration set does not run on SQLite.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('id')->nullable();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();
        });
        PlatformSetting::query()->insert(['key' => 'tax_rate', 'value' => '10']);

        $taxRates = new class {
            public array $created = [];
            public function all(array $params): object { return (object) ['data' => []]; }
            public function create(array $params): object { $this->created = $params; return (object) ['id' => 'txr_gst']; }
        };
        $stripe = new class($taxRates) extends StripeClient {
            public function __construct(private object $fakeTaxRates) { parent::__construct('sk_test_fake'); }
            public function __get($name) { return $name === 'taxRates' ? $this->fakeTaxRates : parent::__get($name); }
        };

        $this->assertSame(['txr_gst'], app(StripeTaxRateService::class)->inclusiveTaxRateIds($stripe, 'aud'));
        $this->assertTrue($taxRates->created['inclusive']);
        $this->assertSame('GST', $taxRates->created['display_name']);
        $this->assertSame(10.0, $taxRates->created['percentage']);
    }
}
