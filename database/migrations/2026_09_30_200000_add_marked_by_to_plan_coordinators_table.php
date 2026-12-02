<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Кто на самом деле поставил отметку согласования.
 *
 * НОП подменяет менеджера в отпуске и ставит отметку за него; действие за
 * другого человека записывается (решение пользователя 2026-09-22). Свою
 * отметку человек ставит сам — тогда здесь он же. У отметок, поставленных до
 * этой миграции, пусто.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_coordinators', function (Blueprint $table) {
            $table->foreignId('marked_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plan_coordinators', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marked_by_id');
        });
    }
};
