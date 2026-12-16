<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('google_reviews_url', 1000)->nullable()->after('website');
        });

        Schema::table('agent_profiles', function (Blueprint $table): void {
            $table->string('google_reviews_url', 1000)->nullable()->after('website');
        });

        Schema::table('builder_profiles', function (Blueprint $table): void {
            $table->string('google_reviews_url', 1000)->nullable()->after('website');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('google_reviews_url'));
        Schema::table('agent_profiles', fn (Blueprint $table) => $table->dropColumn('google_reviews_url'));
        Schema::table('builder_profiles', fn (Blueprint $table) => $table->dropColumn('google_reviews_url'));
    }
};
