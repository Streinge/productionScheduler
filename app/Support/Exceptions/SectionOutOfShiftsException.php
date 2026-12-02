<?php

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * В режиме «по швеям» у основного участка кончились смены в табеле — заказ
 * не сшить, план не собирается. У доп. участка то же самое не ошибка: его
 * заказы уходят на основной участок цеха.
 */
class SectionOutOfShiftsException extends RuntimeException
{
    public function __construct(string $section, ?string $orderNumber)
    {
        parent::__construct(sprintf(
            'План не собран: у участка «%s» в табеле кончились смены — заказ %s не сшить. Переведите на участок швей на экране «Табель».',
            $section,
            $orderNumber ?? 'возможный'
        ));
    }
}
