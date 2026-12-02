<?php

namespace App\Enums;

enum ProductivityMode: string
{
    case Average = 'average';

    case Seamstresses = 'seamstresses';

    public function label(): string
    {
        return match ($this) {
            self::Average => 'Средняя по участку',
            self::Seamstresses => 'По швеям (табель)'
        };
    }
}
