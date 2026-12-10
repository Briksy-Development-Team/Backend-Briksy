<?php

use App\Models\SubscriptionPlan;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SubscriptionPlan::query()->each(function (SubscriptionPlan $plan): void {
            $features = [];

            foreach ($plan->features ?? [] as $feature) {
                $name = trim((string) ($feature['name'] ?? ''));
                if ($name === '') continue;

                // Keep the last row, which is the value shown as authoritative
                // in the plan editor when legacy duplicates exist.
                $features[strtolower($name)] = [
                    'name' => $name,
                    'enabled' => (bool) ($feature['enabled'] ?? false),
                    'value' => array_key_exists('value', $feature) && $feature['value'] !== null
                        ? (int) $feature['value']
                        : null,
                ];
            }

            $reels = $features['reels'] ?? [
                'name' => 'Reels',
                'enabled' => true,
                'value' => 2,
            ];
            $reels['name'] = 'Reels';
            $reels['enabled'] = true;
            if ($reels['value'] === null || (int) $reels['value'] < 1) {
                $reels['value'] = 2;
            }
            $features['reels'] = $reels;

            $plan->update(['features' => array_values($features)]);
        });
    }

    public function down(): void
    {
        // Duplicate feature rows are invalid state and cannot be restored
        // safely.
    }
};
