<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('experience_total_months')->nullable()->after('years_experience');
        });
        DB::table('agent_profiles')->whereNotNull('years_experience')->update(['experience_total_months' => DB::raw('years_experience * 12')]);
    }

    public function down(): void
    {
        Schema::table('agent_profiles', fn (Blueprint $table): Blueprint => $table->dropColumn('experience_total_months'));
    }
};
