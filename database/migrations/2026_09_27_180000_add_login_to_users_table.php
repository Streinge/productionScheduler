<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вход по логину вместо почты (решение пользователя 2026-09-27: «почта не
 * нужна»). Менеджеров импорт заводит сам из ответственных 1С, почты у них нет;
 * логин — фамилия латиницей.
 *
 * `login` обязательный: колонка NOT NULL без значения по умолчанию в SQLite
 * добавляется только в пустую таблицу, поэтому после этой миграции —
 * `migrate:fresh` (решение пользователя: «базу всё равно чистим»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('login')->unique();
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['login']);
            $table->dropColumn('login');
            $table->string('email')->nullable(false)->change();
        });
    }
};
