<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_listings', function (Blueprint $table): void {
            $table->string('archived_from_status')->nullable()->after('status');
        });

        Schema::table('builder_projects', function (Blueprint $table): void {
            $table->string('archived_from_status')->nullable()->after('status');
        });

        Schema::table('home_designs', function (Blueprint $table): void {
            $table->string('archived_from_status')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('home_designs', fn (Blueprint $table) => $table->dropColumn('archived_from_status'));
        Schema::table('builder_projects', fn (Blueprint $table) => $table->dropColumn('archived_from_status'));
        Schema::table('property_listings', fn (Blueprint $table) => $table->dropColumn('archived_from_status'));
    }
};
