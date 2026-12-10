<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->uuid('builder_display_home_id')->nullable()->after('home_design_id');
            $table->uuid('builder_house_land_package_id')->nullable()->after('builder_display_home_id');
            $table->foreign('builder_display_home_id')->references('id')->on('builder_display_homes')->nullOnDelete();
            $table->foreign('builder_house_land_package_id')->references('id')->on('builder_house_land_packages')->nullOnDelete();
            $table->index('builder_display_home_id', 'property_listing_media_display_home_idx');
            $table->index('builder_house_land_package_id', 'property_listing_media_house_land_idx');
        });
    }

    public function down(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->dropForeign(['builder_display_home_id']);
            $table->dropForeign(['builder_house_land_package_id']);
            $table->dropIndex('property_listing_media_display_home_idx');
            $table->dropIndex('property_listing_media_house_land_idx');
            $table->dropColumn(['builder_display_home_id', 'builder_house_land_package_id']);
        });
    }
};
