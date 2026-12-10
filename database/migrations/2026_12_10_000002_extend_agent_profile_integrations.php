<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('property_listing_media', 'agent_profile_id')) {
            Schema::table('property_listing_media', function (Blueprint $table): void {
                $table->foreignUuid('agent_profile_id')->nullable()->after('builder_house_land_package_id')->constrained('agent_profiles')->nullOnDelete();
                $table->index(['agent_profile_id', 'media_type'], 'agent_media_profile_type_idx');
            });
        }

        if (!Schema::hasColumn('inquiries', 'agent_profile_id')) {
            Schema::table('inquiries', function (Blueprint $table): void {
                $table->foreignUuid('agent_profile_id')->nullable()->after('staff_id')->constrained('agent_profiles')->nullOnDelete();
                $table->index(['agent_profile_id', 'created_at'], 'inquiries_agent_profile_created_idx');
            });
        }

        if (!Schema::hasTable('agent_profile_events')) Schema::create('agent_profile_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_profile_id')->constrained('agent_profiles')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 80);
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['agent_profile_id', 'created_at']);
        });

        if (!Schema::hasTable('agent_analytics_events')) Schema::create('agent_analytics_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_profile_id')->constrained('agent_profiles')->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('anonymous_id', 128)->nullable();
            $table->string('event_type', 80);
            $table->string('traffic_source', 80)->nullable();
            $table->string('device_type', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();
            $table->index(['agent_profile_id', 'event_type', 'occurred_at'], 'agent_analytics_lookup_idx');
            $table->index(['organization_id', 'occurred_at'], 'agent_analytics_org_idx');
        });
        else Schema::table('agent_analytics_events', function (Blueprint $table): void {
            $table->index(['agent_profile_id', 'event_type', 'occurred_at'], 'agent_analytics_lookup_idx');
            $table->index(['organization_id', 'occurred_at'], 'agent_analytics_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_analytics_events');
        Schema::dropIfExists('agent_profile_events');
        Schema::table('inquiries', function (Blueprint $table): void {
            $table->dropForeign(['agent_profile_id']);
            $table->dropIndex('inquiries_agent_profile_created_idx');
            $table->dropColumn('agent_profile_id');
        });
        Schema::table('property_listing_media', function (Blueprint $table): void {
            $table->dropForeign(['agent_profile_id']);
            $table->dropIndex('agent_media_profile_type_idx');
            $table->dropColumn('agent_profile_id');
        });
    }
};
