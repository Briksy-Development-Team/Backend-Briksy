<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['property_listings', 'builder_projects', 'home_designs'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'archived_from_status')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('archived_from_status')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['home_designs', 'builder_projects', 'property_listings'] as $tableName) {
            if (Schema::hasColumn($tableName, 'archived_from_status')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn('archived_from_status'));
            }
        }
    }
};
