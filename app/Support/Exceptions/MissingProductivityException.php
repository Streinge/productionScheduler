<?php

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * Участков без производительности не бывает: пока она не задана всем рабочим
 * участкам, план не собирается вообще.
 *
 * Текст пишется для начальника производства, а не для разработчика: что не
 * так, зачем эти числа и где их задать (указание пользователя 2026-09-27 —
 * прежний перечень «участок (операция); …» был непонятен).
 */
class MissingProductivityException extends RuntimeException
{
    /**
     * @param  array<string, string[]>  $sections  «Цех, участок» => названия
     *                                            операций без производительности
     */
    public function __construct(private readonly array $sections)
    {
        $lines = [];

        foreach ($sections as $section => $operations) {
            $lines[] = $section . ' — ' . mb_strtolower(implode(', ', $operations));
        }

        parent::__construct(
            'Не задана производительность — без неё не посчитать, сколько длится заказ. '
            . 'Не хватает: ' . implode('; ', $lines) . '. '
            . 'Заполните пустые поля на экране «Производительность участков».'
        );
    }

    /**
     * @return array<string, string[]>
     */
    public function sections(): array
    {
        return $this->sections;
    }
}
