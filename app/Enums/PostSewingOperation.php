<?php

namespace App\Enums;

enum PostSewingOperation: string
{
    case Fittings     = 'fittings';       // Фурнитура
    case Pressing     = 'pressing';       // ВТО
    case LogoPrinting = 'logo_printing';  // Нанесение логотипов
    case Embroidery   = 'embroidery';     // Вышивка
    case Packaging    = 'packaging';      // Упаковка

    public function label(): string
    {
        return match ($this) {
            self::Fittings     => 'Фурнитура',
            self::Pressing     => 'ВТО',
            self::LogoPrinting => 'Нанесение логотипов',
            self::Embroidery   => 'Вышивка',
            self::Packaging    => 'Упаковка',
        };
    }
}
