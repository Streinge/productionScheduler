<?php

namespace App\Enums;

enum SewingCostSource: string
{
    case OneC = 'oneC';
    case HeadProduction = 'headProduction';
    case Manager = 'manager';
    case File = 'file';

    public function label(): string
    {
        return match($this) {
            self::OneC => 'Из 1С',
            self::HeadProduction => 'Ввёл начальник производства',
            self::Manager => 'Ввёл менеджер',
            self::File => 'Из файла цен',
        };
    }
}
