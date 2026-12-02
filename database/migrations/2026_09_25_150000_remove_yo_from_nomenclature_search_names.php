<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Пересчёт `search_name` под новое правило: «е» вместо «ё».
 *
 * Правило здесь записано заново, а не взято из `Nomenclature::searchForm()`:
 * миграция обязана делать то же самое и через год, когда метод модели
 * поменяют.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('nomenclatures')->orderBy('id')->each(function (object $row) {
            DB::table('nomenclatures')
                ->where('id', $row->id)
                ->update(['search_name' => str_replace('ё', 'е', mb_strtolower($row->name))]);
        });
    }

    public function down(): void
    {
        DB::table('nomenclatures')->orderBy('id')->each(function (object $row) {
            DB::table('nomenclatures')
                ->where('id', $row->id)
                ->update(['search_name' => mb_strtolower($row->name)]);
        });
    }
};
