<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Швею можно завести вручную, без сотрудника 1С (решение пользователя
 * 2026-10-03): новая или почему-то отсутствующая в 1С. У такой ссылки на 1С
 * нет. Уникальность остаётся: пустых значений SQLite в уникальном индексе
 * допускает сколько угодно.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seamstresses', function (Blueprint $table) {
            $table->string('onec_ref', 32)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('seamstresses', function (Blueprint $table) {
            $table->string('onec_ref', 32)->nullable(false)->change();
        });
    }
};
