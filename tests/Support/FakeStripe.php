<?php

namespace Tests\Support;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/** Answers Stripe API calls from memory, so tests never reach Stripe. */
class FakeStripe implements ClientInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $objects = [];

    public bool $down = false;

    public int $calls = 0;

    public static function install(): self
    {
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.webhook_secret' => 'whsec_fake']);
        ApiRequestor::setHttpClient($fake = new self());

        return $fake;
    }

    /** @param array<string, string> $metadata */
    public function paidCheckout(string $session, string $subscription, array $metadata, int $created = 1767139200): void
    {
        $this->objects[$session] = ['id' => $session, 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_1', 'subscription' => $subscription, 'invoice' => 'in_'.$subscription, 'metadata' => $metadata];
        $this->objects[$subscription] = ['id' => $subscription, 'object' => 'subscription', 'status' => 'active', 'customer' => 'cus_1', 'currency' => 'aud', 'created' => $created, 'metadata' => $metadata, 'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'current_period_start' => $created, 'current_period_end' => $created + 2592000, 'price' => ['id' => 'price_1', 'object' => 'price', 'unit_amount' => 69900]]]]];
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->calls++;
        $object = $this->objects[basename((string) parse_url($absUrl, PHP_URL_PATH))] ?? null;
        if ($this->down || !$object) {
            return [json_encode(['error' => ['message' => 'unavailable', 'type' => 'api_error']]), $this->down ? 500 : 404, []];
        }

        return [json_encode($object), 200, []];
    }
}
