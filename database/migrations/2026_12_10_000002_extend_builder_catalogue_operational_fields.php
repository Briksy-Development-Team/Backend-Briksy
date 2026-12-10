<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('builder_display_homes', function (Blueprint $table): void {
            $table->string('display_village')->nullable()->after('name');
            $table->boolean('appointment_required')->default(false)->after('opening_hours');
            $table->string('contact_phone')->nullable()->after('appointment_required');
            $table->text('accessibility_information')->nullable()->after('contact_phone');
            $table->boolean('is_temporarily_closed')->default(false)->after('accessibility_information');
            $table->string('availability_status')->default('available')->after('is_temporarily_closed');
        });

        Schema::table('builder_house_land_packages', function (Blueprint $table): void {
            $table->string('estate_name')->nullable()->after('name');
            $table->string('lot_number')->nullable()->after('estate_name');
            $table->decimal('land_area_sqm', 12, 2)->nullable()->after('postcode');
            $table->decimal('house_area_sqm', 12, 2)->nullable()->after('land_area_sqm');
            $table->decimal('estimated_additional_costs', 12, 2)->nullable()->after('total_price');
            $table->string('construction_status')->default('proposed')->after('estimated_additional_costs');
            $table->string('availability_status')->default('available')->after('construction_status');
            $table->json('inclusions')->nullable()->after('pricing_disclaimer');
        });
    }

    public function down(): void
    {
        Schema::table('builder_display_homes', function (Blueprint $table): void {
            $table->dropColumn(['display_village', 'appointment_required', 'contact_phone', 'accessibility_information', 'is_temporarily_closed', 'availability_status']);
        });
        Schema::table('builder_house_land_packages', function (Blueprint $table): void {
            $table->dropColumn(['estate_name', 'lot_number', 'land_area_sqm', 'house_area_sqm', 'estimated_additional_costs', 'construction_status', 'availability_status', 'inclusions']);
        });
    }
};
