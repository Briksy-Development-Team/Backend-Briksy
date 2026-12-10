<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('agent_type_id')->constrained('organization_types')->restrictOnDelete();
            $table->string('slug')->unique();
            $table->string('display_name')->nullable();
            $table->string('designation')->nullable();
            $table->string('tagline')->nullable();
            $table->text('short_introduction')->nullable();
            $table->longText('biography')->nullable();
            $table->unsignedSmallInteger('years_experience')->nullable();
            $table->string('licence_number')->nullable();
            $table->string('licence_state')->nullable();
            $table->json('qualifications')->nullable();
            $table->json('specialisations')->nullable();
            $table->json('service_areas')->nullable();
            $table->json('languages')->nullable();
            $table->string('professional_email')->nullable();
            $table->string('professional_phone')->nullable();
            $table->string('website')->nullable();
            $table->json('social_links')->nullable();
            $table->string('photo_url')->nullable();
            $table->string('cover_image_url')->nullable();
            $table->string('status')->default('draft');
            $table->boolean('is_visible')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['organization_id', 'status', 'is_visible']);
            $table->index(['agent_type_id', 'status', 'is_visible']);
        });

        Schema::create('property_agent_profiles', function (Blueprint $table): void {
            $table->foreignUuid('property_listing_id')->constrained('property_listings')->cascadeOnDelete();
            $table->foreignUuid('agent_profile_id')->constrained('agent_profiles')->cascadeOnDelete();
            $table->string('role')->default('primary');
            $table->timestamps();
            $table->primary(['property_listing_id', 'agent_profile_id']);
            $table->index(['agent_profile_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_agent_profiles');
        Schema::dropIfExists('agent_profiles');
    }
};
