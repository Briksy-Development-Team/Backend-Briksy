<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('home_design_approval_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('home_design_id');
            $table->uuid('user_id')->nullable();
            $table->string('action', 40);
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->foreign('home_design_id')->references('id')->on('home_designs')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['home_design_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_design_approval_events');
    }
};
