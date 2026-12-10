<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inclusion_packages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name');
            $table->string('type', 80)->nullable();
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->string('status')->default('active');
            $table->json('images')->nullable();
            $table->string('document_url')->nullable();
            $table->timestamps();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->index(['organization_id', 'status'], 'ip_org_status_idx');
        });
        Schema::create('home_design_inclusion_packages', function (Blueprint $table): void {
            $table->uuid('home_design_id');
            $table->uuid('inclusion_package_id');
            $table->boolean('is_default')->default(false);
            $table->decimal('additional_cost', 12, 2)->nullable();
            $table->primary(['home_design_id', 'inclusion_package_id']);
            $table->foreign('home_design_id')->references('id')->on('home_designs')->cascadeOnDelete();
            $table->foreign('inclusion_package_id')->references('id')->on('inclusion_packages')->cascadeOnDelete();
        });
        Schema::table('builder_enquiries', function (Blueprint $table): void { $table->json('selection_snapshot')->nullable()->after('preferences'); });
    }

    public function down(): void
    {
        Schema::table('builder_enquiries', fn (Blueprint $table) => $table->dropColumn('selection_snapshot'));
        Schema::dropIfExists('home_design_inclusion_packages');
        Schema::dropIfExists('inclusion_packages');
    }
};
