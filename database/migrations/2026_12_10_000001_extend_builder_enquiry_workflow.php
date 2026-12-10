<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->string('enquiry_type')->default('general_builder')->after('house_land_package_id');
            $table->string('preferred_contact_method')->nullable()->after('mobile_number');
            $table->boolean('privacy_acknowledged')->default(false)->after('preferred_contact_method');
            $table->index(['organization_id', 'enquiry_type']);
        });
    }

    public function down(): void
    {
        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->dropIndex('builder_enquiries_organization_id_enquiry_type_index');
            $table->dropColumn(['enquiry_type', 'preferred_contact_method', 'privacy_acknowledged']);
        });
    }
};
