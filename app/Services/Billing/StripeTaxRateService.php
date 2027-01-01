<?php

namespace App\Services\Billing;

use App\Models\PlatformSetting;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;

/**
 * Resolves the GST-inclusive Stripe tax rate shared by every subscription
 * checkout, so monthly and yearly invoices show the same GST breakdown.
 */
class StripeTaxRateService
{
    /**
     * @return array<int, string> Stripe tax rate IDs; empty when no tax is configured.
     */
    public function inclusiveTaxRateIds(StripeClient $stripe, string $currency): array
    {
        $percentage = $this->percentage();

        return $percentage > 0 ? [$this->getOrCreate($stripe, $percentage, strtoupper($currency))] : [];
    }

    public function percentage(): float
    {
        $percentage = round((float) (PlatformSetting::query()->where('key', 'tax_rate')->value('value') ?? 0), 4);
        if ($percentage < 0 || $percentage > 100) {
            throw ValidationException::withMessages([
                'tax_rate' => 'The configured platform tax rate must be between 0 and 100.',
            ]);
        }

        return $percentage;
    }

    private function getOrCreate(StripeClient $stripe, float $percentage, string $currency): string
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
}
