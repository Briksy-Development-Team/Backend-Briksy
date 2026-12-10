<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('builder_profile_approval_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('builder_profile_id')->constrained('builder_profiles')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40)->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->index(['builder_profile_id', 'created_at'], 'builder_profile_events_profile_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_profile_approval_events');
    }
};
