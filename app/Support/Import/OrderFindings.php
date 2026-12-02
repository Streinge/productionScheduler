<?php

namespace App\Support\Import;

/**
 * Все причины разбора заказа.
 *
 * Одно место на импорт и на сравнение «изменился ли заказ»: если бы они
 * считали причины по-разному, заказ на разборе объявлялся бы изменившимся в
 * каждом прогоне. Цена по файлам цен уже подставлена источником
 * (`PricedOrderSource`), её проблемы сканер видит в самом заказе.
 */
final class OrderFindings
{
    public function __construct(private readonly ManualReviewScanner $scanner) {}

    /**
     * @return ManualReviewFinding[]
     */
    public function of(SourceOrder $order): array
    {
        return $this->scanner->scan($order);
    }
}
