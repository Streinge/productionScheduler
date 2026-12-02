<?php

namespace App\Enums;

/**
 * Операция участка, для которой задана средняя производительность.
 *
 * Пошив занимает очередь участка. Фурнитура и упаковка — хвост заказа: их
 * делают другие люди, поэтому хвост предыдущего заказа накладывается на пошив
 * следующего и очередь не занимает.
 */
enum ProductivityOperation: string
{
    case Sewing = 'sewing';
    case Fittings = 'fittings';
    case Packaging = 'packaging';

    public function label(): string
    {
        return match ($this) {
            self::Sewing => 'Пошив',
            self::Fittings => 'Фурнитура',
            self::Packaging => 'Упаковка',
        };
    }

    /**
     * Операции хвоста заказа, по порядку выполнения.
     *
     * @return self[]
     */
    public static function tail(): array
    {
        return [self::Fittings, self::Packaging];
    }
}
