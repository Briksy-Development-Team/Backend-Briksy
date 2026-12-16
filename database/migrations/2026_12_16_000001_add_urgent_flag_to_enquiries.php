<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inquiries', function (Blueprint $table): void {
            $table->boolean('is_urgent')->default(false)->after('status');
            $table->index(['organization_id', 'is_urgent', 'status']);
        });

        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->boolean('is_urgent')->default(false)->after('status');
            $table->index(['organization_id', 'is_urgent', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('inquiries', function (Blueprint $table): void {
            $table->dropIndex('inquiries_organization_id_is_urgent_status_index');
            $table->dropColumn('is_urgent');
        });

        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->dropIndex('builder_enquiries_organization_id_is_urgent_status_index');
            $table->dropColumn('is_urgent');
        });
    }
};
