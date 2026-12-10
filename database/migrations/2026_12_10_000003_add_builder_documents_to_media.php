<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->uuid('builder_profile_id')->nullable()->after('home_design_id');
            $table->index('builder_profile_id', 'property_listing_media_builder_profile_idx');
            $table->foreign('builder_profile_id')->references('id')->on('builder_profiles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->dropForeign(['builder_profile_id']);
            $table->dropIndex('property_listing_media_builder_profile_idx');
            $table->dropColumn('builder_profile_id');
        });
    }
};
