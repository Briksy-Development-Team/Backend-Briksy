<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_analytics_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('property_listing_id');
            $table->uuid('organization_id');
            $table->uuid('user_id')->nullable();
            $table->string('anonymous_id', 128)->nullable();
            $table->string('session_id', 128)->nullable();
            $table->string('event_type', 80);
            $table->string('traffic_source', 80)->nullable();
            $table->string('device_type', 40)->nullable();
            $table->string('platform', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();

            $table->foreign('property_listing_id')->references('id')->on('property_listings')->cascadeOnDelete();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->unique(['property_listing_id', 'idempotency_key'], 'property_analytics_idempotency_unique');
            $table->index(['property_listing_id', 'event_type', 'occurred_at'], 'property_analytics_event_lookup');
            $table->index(['organization_id', 'occurred_at'], 'property_analytics_org_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_analytics_events');
    }
};
