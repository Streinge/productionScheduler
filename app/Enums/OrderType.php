<?php

namespace App\Enums;

/**
 * Тип заказа (решение пользователя 2026-09-29): проставляется при импорте и
 * решает, куда заказ можно переносить. Трикотаж пока не используется — пошив
 * получает «спецодежду».
 */
enum OrderType: string
{
    case Knitwear = 'knitwear';
    case Workwear = 'workwear';
    case Embroidery = 'embroidery';
    case Logo = 'logo';

    public function label(): string
    {
        return match($this) {
            self::Knitwear => 'Трикотаж',
            self::Workwear => 'Спецодежда',
            self::Embroidery => 'Вышивка',
            self::Logo => 'Логотип',
        };
    }
}
