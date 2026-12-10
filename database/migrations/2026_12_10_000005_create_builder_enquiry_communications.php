<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('builder_enquiry_communications')) {
            Schema::create('builder_enquiry_communications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('builder_enquiry_id');
                $table->uuid('user_id')->nullable();
                $table->string('channel', 30);
                $table->string('direction', 20)->default('outbound');
                $table->string('subject')->nullable();
                $table->text('body');
                $table->timestamp('occurred_at');
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->foreign('builder_enquiry_id')->references('id')->on('builder_enquiries')->cascadeOnDelete();
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        $indexExists = match (DB::connection()->getDriverName()) {
            'mysql' => collect(DB::select("SHOW INDEX FROM builder_enquiry_communications WHERE Key_name = 'builder_enquiry_comm_occurred_idx'"))->isNotEmpty(),
            'sqlite' => collect(DB::select("PRAGMA index_list('builder_enquiry_communications')"))->contains(fn (object $index): bool => ($index->name ?? null) === 'builder_enquiry_comm_occurred_idx'),
            default => false,
        };
        if (!$indexExists) {
            Schema::table('builder_enquiry_communications', function (Blueprint $table): void {
                $table->index(['builder_enquiry_id', 'occurred_at'], 'builder_enquiry_comm_occurred_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_enquiry_communications');
    }
};
