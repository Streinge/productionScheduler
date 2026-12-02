<?php

namespace App\Support\OneC;

use App\Models\ProductionOrder;
use Illuminate\Support\Collection;

/**
 * Запись «Подразделения» в 1С прямо при сохранении плана (решение
 * пользователя 2026-09-27: «делаем как делает 1С» — не сохранилось, сразу
 * сказали почему).
 *
 * Контракт, а не сразу класс: сохранение плана проверяют десятки тестов, и
 * без подмены каждый из них ходил бы в настоящую 1С.
 */
interface DepartmentSync
{
    /**
     * @param  Collection<int, ProductionOrder>  $orders  заказы с новым участком
     *                                                   (`workshop_section_id`), ещё не сохранённые
     * @return string[]  отказы — «номер/год: причина»; пусто — 1С приняла всё
     */
    public function write(Collection $orders): array;
}
