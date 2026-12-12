<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->uuid('service_category_id')->nullable()->after('type_id');
            $table->index('service_category_id');
            $table->foreign('service_category_id')
                ->references('id')
                ->on('service_categories')
                ->nullOnDelete();
        });

        // Keep every legacy service usable while connecting records that can
        // be matched unambiguously to the existing managed category catalog.
        DB::statement(<<<'SQL'
            UPDATE services
            SET service_category_id = (
                SELECT sc.id
                FROM service_categories sc
                WHERE LOWER(TRIM(sc.slug)) = LOWER(TRIM(services.slug))
                   OR LOWER(TRIM(sc.name)) = LOWER(TRIM(services.category))
                   OR LOWER(TRIM(sc.name)) = LOWER(TRIM(services.name))
                ORDER BY CASE
                    WHEN LOWER(TRIM(sc.slug)) = LOWER(TRIM(services.slug)) THEN 0
                    WHEN LOWER(TRIM(sc.name)) = LOWER(TRIM(services.category)) THEN 1
                    ELSE 2
                END, sc.id
                LIMIT 1
            )
            WHERE service_category_id IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->dropForeign(['service_category_id']);
            $table->dropIndex(['service_category_id']);
            $table->dropColumn('service_category_id');
        });
    }
};
