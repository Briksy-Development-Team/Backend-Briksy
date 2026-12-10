<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_reels', function (Blueprint $table): void {
            $table->text('thumbnail_url')->nullable()->after('file_url');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_reels', function (Blueprint $table): void {
            $table->dropColumn('thumbnail_url');
        });
    }
};
