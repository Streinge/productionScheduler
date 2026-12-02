<?php

namespace App\Support\Seamstresses;

use RuntimeException;

/**
 * У участка кончились смены: дальше в табеле на нём никого, и заказ не
 * сшить. На доп. участке это значит «заказ уходит на основной» (решение
 * пользователя 2026-10-03), на основном — ошибка сборки плана.
 */
final class ShiftsRunOutException extends RuntimeException
{
    public function __construct(public readonly int $sectionId)
    {
        parent::__construct("Участок {$sectionId}: в табеле нет рабочих дней, заказ не сшить");
    }
}
