<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->uuid('assigned_to')->nullable()->after('organization_id');
            $table->text('internal_notes')->nullable()->after('message');
            $table->timestamp('follow_up_at')->nullable()->after('closed_at');
            $table->foreign('assigned_to')->references('id')->on('users')->nullOnDelete();
            $table->index(['organization_id', 'assigned_to']);
        });

        Schema::create('builder_enquiry_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('builder_enquiry_id');
            $table->uuid('user_id')->nullable();
            $table->string('event_type', 50);
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->text('note')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->foreign('builder_enquiry_id')->references('id')->on('builder_enquiries')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['builder_enquiry_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_enquiry_events');
        Schema::table('builder_enquiries', function (Blueprint $table): void {
            $table->dropForeign(['assigned_to']);
            $table->dropIndex(['organization_id', 'assigned_to']);
            $table->dropColumn(['assigned_to', 'internal_notes', 'follow_up_at']);
        });
    }
};
