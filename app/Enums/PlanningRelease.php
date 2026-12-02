<?php

namespace App\Enums;

/**
 * Чем кончилась сессия планирования.
 *
 * Хранится ради разбора потом: «план не сохранился» выглядит одинаково и когда
 * НПР вышел без сохранения, и когда у него закрылась вкладка.
 */
enum PlanningRelease: string
{
    case Saved = 'saved';
    case Cancelled = 'cancelled';
    case Timeout = 'timeout';

    public function label(): string
    {
        return match ($this) {
            self::Saved => 'план сохранён',
            self::Cancelled => 'выход без сохранения',
            self::Timeout => 'бездействие',
        };
    }
}
