<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->unsignedSmallInteger('duration_months')->nullable()->after('billing_cycle');
            $table->timestamp('ends_at')->nullable()->after('duration_months');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->dropColumn(['duration_months', 'ends_at']);
        });
    }
};
