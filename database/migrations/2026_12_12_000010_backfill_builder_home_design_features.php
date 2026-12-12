<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('subscription_plans')
            ->where('plan_family', 'builders')
            ->whereIn('name', ['Builder Growth', 'Builder Enterprise'])
            ->orderBy('id')
            ->get(['id', 'name', 'features'])
            ->each(function (object $plan): void {
                $features = json_decode((string) $plan->features, true) ?: [];
                $index = null;
                foreach ($features as $key => $feature) {
                    if (strcasecmp((string) ($feature['name'] ?? ''), 'Home Designs') === 0) {
                        $index = $key;
                        break;
                    }
                }

                $homeDesign = [
                    'name' => 'Home Designs',
                    'enabled' => true,
                    'value' => $plan->name === 'Builder Enterprise' ? 25 : 5,
                ];

                if ($index === null) {
                    $features[] = $homeDesign;
                } else {
                    $features[$index] = array_merge($features[$index], $homeDesign);
                }

                DB::table('subscription_plans')
                    ->where('id', $plan->id)
                    ->update(['features' => json_encode(array_values($features))]);
            });
    }

    public function down(): void
    {
        // Keep the feature row on rollback; removing it could disable existing
        // builder home designs that were created after this migration.
    }
};
