<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->uuid('home_design_id')->nullable()->after('builder_project_id');
            $table->foreign('home_design_id')->references('id')->on('home_designs')->nullOnDelete();
            $table->index('home_design_id', 'property_listing_media_home_design_idx');
        });
    }

    public function down(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->dropForeign(['home_design_id']);
            $table->dropIndex('property_listing_media_home_design_idx');
            $table->dropColumn('home_design_id');
        });
    }
};
