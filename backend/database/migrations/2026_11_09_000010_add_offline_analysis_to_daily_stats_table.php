<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Розбір офлайн-активностей дня так, як він є у xlsx-звіті: таблиця з
 * «Пропущено», зведення по активностях, розподіл за тривалістю і звірка.
 * LONGTEXT, а не JSON — з тієї ж причини, що й інші JSON-колонки на MySQL
 * (див. 2026_09_29_000020_store_json_columns_as_text_on_mysql).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_stats', function (Blueprint $table) {
            $table->longText('offline_analysis')->nullable()->after('idle_activities');
        });
    }

    public function down(): void
    {
        Schema::table('daily_stats', function (Blueprint $table) {
            $table->dropColumn('offline_analysis');
        });
    }
};
