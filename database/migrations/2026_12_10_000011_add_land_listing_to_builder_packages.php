<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('builder_house_land_packages', function (Blueprint $table): void {
            $table->uuid('land_property_listing_id')->nullable()->after('variant_id');
            $table->foreign('land_property_listing_id', 'builder_packages_land_listing_fk')
                ->references('id')->on('property_listings')->nullOnDelete();
            $table->index(['land_property_listing_id', 'status'], 'builder_packages_land_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('builder_house_land_packages', function (Blueprint $table): void {
            $table->dropForeign('builder_packages_land_listing_fk');
            $table->dropIndex('builder_packages_land_status_idx');
            $table->dropColumn('land_property_listing_id');
        });
    }
};
