<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('builder_catalogue_approval_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('catalogue_type', 120);
            $table->uuid('catalogue_id');
            $table->uuid('user_id')->nullable();
            $table->string('action', 40);
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['catalogue_type', 'catalogue_id', 'created_at'], 'builder_catalogue_approval_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_catalogue_approval_events');
    }
};
