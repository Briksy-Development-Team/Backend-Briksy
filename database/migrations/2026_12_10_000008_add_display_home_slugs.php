<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('builder_display_homes', function (Blueprint $table): void {
            $table->string('slug', 180)->nullable()->after('name');
            $table->index(['organization_id', 'slug'], 'builder_display_homes_org_slug_idx');
        });

        foreach (\App\Models\BuilderDisplayHome::query()->whereNull('slug')->cursor() as $displayHome) {
            $displayHome->forceFill(['slug' => Str::slug($displayHome->name) . '-' . substr($displayHome->id, 0, 8)])->saveQuietly();
        }
    }

    public function down(): void
    {
        Schema::table('builder_display_homes', function (Blueprint $table): void {
            $table->dropIndex('builder_display_homes_org_slug_idx');
            $table->dropColumn('slug');
        });
    }
};
