<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('inquiries', 'abn')) {
            Schema::table('inquiries', function (Blueprint $table): void {
                $table->string('abn', 11)->nullable()->after('company_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inquiries', 'abn')) {
            Schema::table('inquiries', function (Blueprint $table): void {
                $table->dropColumn('abn');
            });
        }
    }
};
