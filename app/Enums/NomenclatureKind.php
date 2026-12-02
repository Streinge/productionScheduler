<?php

namespace App\Enums;

enum NomenclatureKind: string
{
    case Product = 'product';
    case Material = 'material';
    case Service = 'service';

    public function label(): string
    {
        return match($this) {
            self::Product => 'Готовое изделие',
            self::Material => 'Материалы',
            self::Service => 'Услуга',
        };
    }
}