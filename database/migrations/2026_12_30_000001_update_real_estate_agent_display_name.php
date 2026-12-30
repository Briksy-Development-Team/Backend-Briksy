<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('organization_types')
            ->where('slug', 'real-estate-agent')
            ->update([
                'name' => 'Real Estate Agencies',
                'display_name' => 'Real Estate Agencies',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('organization_types')
            ->where('slug', 'real-estate-agent')
            ->update([
                'name' => 'Real Estate Agents',
                'display_name' => 'Real Estate Agents',
                'updated_at' => now(),
            ]);
    }
};
