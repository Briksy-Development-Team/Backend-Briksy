<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('builder_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->unique();
            $table->string('tagline')->nullable();
            $table->text('short_introduction')->nullable();
            $table->longText('company_description')->nullable();
            $table->json('specialisations')->nullable();
            $table->json('service_areas')->nullable();
            $table->json('brand_colours')->nullable();
            $table->string('website')->nullable();
            $table->json('social_links')->nullable();
            $table->string('abn')->nullable();
            $table->string('acn')->nullable();
            $table->string('licence_number')->nullable();
            $table->unsignedSmallInteger('years_in_business')->nullable();
            $table->string('verification_status')->default('unverified');
            $table->boolean('is_published')->default(false);
            $table->json('faqs')->nullable();
            $table->timestamps();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('home_designs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('created_by')->nullable();
            $table->string('name');
            $table->string('reference', 80)->nullable();
            $table->string('slug');
            $table->string('category', 100)->nullable();
            $table->string('collection', 100)->nullable();
            $table->string('status')->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->text('short_description')->nullable();
            $table->longText('description')->nullable();
            $table->json('specifications')->nullable();
            $table->json('features')->nullable();
            $table->json('construction_information')->nullable();
            $table->json('pricing')->nullable();
            $table->json('service_areas')->nullable();
            $table->string('verification_status')->default('unverified');
            $table->uuid('reviewed_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['organization_id', 'slug']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('home_design_variants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('home_design_id');
            $table->string('name');
            $table->string('reference', 80)->nullable();
            $table->string('status')->default('active');
            $table->json('specifications')->nullable();
            $table->json('pricing')->nullable();
            $table->json('minimum_lot_requirements')->nullable();
            $table->json('floorplans')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->cascadeOnDelete();
            $table->index(['home_design_id', 'status']);
        });

        Schema::create('home_design_facades', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('home_design_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('architectural_style')->nullable();
            $table->string('classification')->default('standard');
            $table->decimal('additional_cost', 12, 2)->nullable();
            $table->json('images')->nullable();
            $table->json('variant_ids')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->cascadeOnDelete();
            $table->index(['home_design_id', 'status']);
        });

        Schema::create('home_design_interior_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('home_design_id');
            $table->string('category', 80);
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('additional_cost', 12, 2)->nullable();
            $table->json('images')->nullable();
            $table->json('variant_ids')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_upgrade')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->cascadeOnDelete();
            $table->index(['home_design_id', 'category', 'status'], 'hdio_design_category_status_idx');
        });

        Schema::create('builder_display_homes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('home_design_id')->nullable();
            $table->uuid('variant_id')->nullable();
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('suburb')->nullable();
            $table->string('state', 50)->nullable();
            $table->string('postcode', 10)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('opening_hours')->nullable();
            $table->text('description')->nullable();
            $table->json('images')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->nullOnDelete();
            $table->foreign('variant_id')->references('id')->on('home_design_variants')->nullOnDelete();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('builder_house_land_packages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('home_design_id')->nullable();
            $table->uuid('variant_id')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->string('address')->nullable();
            $table->string('suburb')->nullable();
            $table->string('state', 50)->nullable();
            $table->string('postcode', 10)->nullable();
            $table->decimal('land_price', 12, 2)->nullable();
            $table->decimal('house_price', 12, 2)->nullable();
            $table->decimal('total_price', 12, 2)->nullable();
            $table->string('pricing_status')->default('contact_builder');
            $table->text('pricing_disclaimer')->nullable();
            $table->text('description')->nullable();
            $table->json('images')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->nullOnDelete();
            $table->foreign('variant_id')->references('id')->on('home_design_variants')->nullOnDelete();
            $table->unique(['organization_id', 'slug']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('builder_enquiries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('home_design_id')->nullable();
            $table->uuid('variant_id')->nullable();
            $table->uuid('display_home_id')->nullable();
            $table->uuid('house_land_package_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('mobile_number')->nullable();
            $table->string('land_status')->nullable();
            $table->string('budget')->nullable();
            $table->string('timeline')->nullable();
            $table->text('message')->nullable();
            $table->json('preferences')->nullable();
            $table->string('status')->default('new');
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->nullOnDelete();
            $table->foreign('variant_id')->references('id')->on('home_design_variants')->nullOnDelete();
            $table->foreign('display_home_id')->references('id')->on('builder_display_homes')->nullOnDelete();
            $table->foreign('house_land_package_id')->references('id')->on('builder_house_land_packages')->nullOnDelete();
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_enquiries');
        Schema::dropIfExists('builder_house_land_packages');
        Schema::dropIfExists('builder_display_homes');
        Schema::dropIfExists('home_design_interior_options');
        Schema::dropIfExists('home_design_facades');
        Schema::dropIfExists('home_design_variants');
        Schema::dropIfExists('home_designs');
        Schema::dropIfExists('builder_profiles');
    }
};
