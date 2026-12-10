<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->string('document_category', 50)->nullable()->after('media_type');
            $table->index('document_category', 'property_listing_media_document_category_idx');
        });
    }

    public function down(): void
    {
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->dropIndex('property_listing_media_document_category_idx');
            $table->dropColumn('document_category');
        });
    }
};
