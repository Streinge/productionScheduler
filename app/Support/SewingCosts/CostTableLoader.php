<?php

namespace App\Support\SewingCosts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Загрузка файла цен в его таблицу (решение пользователя 2026-10-02):
 * прежние строки остаются историей с `is_actual = false`, строки файла
 * добавляются действующими. Всё — одной транзакцией: упавшая загрузка не
 * оставляет таблицу без действующих цен.
 */
final class CostTableLoader
{
    /**
     * Строк в одном INSERT: 100 × 7 колонок = 700 параметров — меньше
     * предела 999 у SQLite до 3.32 (вопрос 260).
     */
    private const ROWS_PER_INSERT = 100;

    /**
     * @param  class-string<Model>     $model
     * @param  array<int, array>       $rows
     */
    public function load(string $model, array $rows): void
    {
        DB::transaction(function () use ($model, $rows) {
            $model::query()->where('is_actual', true)->update(['is_actual' => false]);

            $now = now();

            foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
                $model::query()->insert(array_map(
                    fn (array $row) => [...$row, 'is_actual' => true, 'created_at' => $now, 'updated_at' => $now],
                    $chunk
                ));
            }
        });
    }
}
