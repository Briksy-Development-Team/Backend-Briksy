<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('builder_analytics_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('home_design_id')->nullable();
            $table->uuid('display_home_id')->nullable();
            $table->uuid('house_land_package_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->string('event_type', 80);
            $table->string('anonymous_id', 128)->nullable();
            $table->string('session_id', 128)->nullable();
            $table->string('traffic_source', 80)->nullable();
            $table->string('device_type', 40)->nullable();
            $table->string('platform', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->nullOnDelete();
            $table->foreign('display_home_id')->references('id')->on('builder_display_homes')->nullOnDelete();
            $table->foreign('house_land_package_id')->references('id')->on('builder_house_land_packages')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['organization_id', 'event_type', 'occurred_at'], 'bae_org_event_time_idx');
            $table->index(['home_design_id', 'event_type', 'occurred_at'], 'bae_design_event_time_idx');
            $table->unique(['organization_id', 'idempotency_key'], 'bae_org_idempotency_uq');
        });
    }

    public function down(): void { Schema::dropIfExists('builder_analytics_events'); }
};
