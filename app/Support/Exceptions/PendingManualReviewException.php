<?php

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * Пока начальник производства не разобрал заказы, планирование не закончено:
 * план не собирается, а приложение показывает прежний действующий план с
 * пометкой, что данные неактуальны.
 */
class PendingManualReviewException extends RuntimeException
{
    /**
     * @param  string[]  $orders  ключи «номер/год» заказов, ждущих разбора
     */
    public function __construct(private readonly array $orders)
    {
        parent::__construct(
            'Сборка невозможна, заказы ждут разбора начальника производства: '
            . implode(', ', $orders)
        );
    }

    /**
     * @return string[]
     */
    public function orders(): array
    {
        return $this->orders;
    }
}
