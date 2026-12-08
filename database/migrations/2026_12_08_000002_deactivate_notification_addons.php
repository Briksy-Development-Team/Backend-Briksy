<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('addons')
            ->whereIn('slug', ['email-notifications', 'sms-notifications'])
            ->update(['is_active' => false]);
    }

    public function down(): void
    {
        DB::table('addons')
            ->whereIn('slug', ['email-notifications', 'sms-notifications'])
            ->update(['is_active' => true]);
    }
};
