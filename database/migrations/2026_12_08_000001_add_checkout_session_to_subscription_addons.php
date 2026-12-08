<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->string('stripe_checkout_session_id')->nullable()->index()->after('stripe_price_id');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_addons', function (Blueprint $table): void {
            $table->dropIndex(['stripe_checkout_session_id']);
            $table->dropColumn('stripe_checkout_session_id');
        });
    }
};
