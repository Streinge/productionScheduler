<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Участок швеи в конкретный день (решение пользователя 2026-10-03): НПР
 * переводит швею с даты на другой участок своего цеха — с Основного на
 * Парадку и обратно. Пусто — швея на своём базовом участке
 * (`seamstresses.workshop_section_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seamstress_timesheet_days', function (Blueprint $table) {
            $table->foreignId('workshop_section_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('seamstress_timesheet_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workshop_section_id');
        });
    }
};
