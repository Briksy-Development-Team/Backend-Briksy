<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->uuid('service_category_id')->nullable()->after('type_id');
            $table->foreign('service_category_id')->references('id')->on('service_categories')->nullOnDelete();
            $table->index('service_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropForeign(['service_category_id']);
            $table->dropIndex(['service_category_id']);
            $table->dropColumn('service_category_id');
        });
    }
};
