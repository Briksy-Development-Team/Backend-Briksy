<?php

use App\Models\Addon;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Addon::withTrashed()
            ->where('slug', 'briksy-exclusive')
            ->update([
                'name' => 'Briksy Exclusive',
                'description' => 'Places your properties and services above other listings and marks them with a Briksy Exclusive tag.',
                'feature_key' => 'briksy_exclusive',
                'is_active' => true,
            ]);
    }

    public function down(): void
    {
        // Keep the add-on name stable for existing purchases and invoices.
    }
};
