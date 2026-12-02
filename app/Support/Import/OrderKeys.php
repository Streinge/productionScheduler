<?php

namespace App\Support\Import;

use InvalidArgumentException;

final class OrderKeys
{
    /**
     * @param  string[]  $raw
     * @return array<int, array{0: string, 1: int}>
     *
     * @throws InvalidArgumentException
     */
    public static function parse(array $raw): array
    {
        $keys = [];

        foreach ($raw as $key) {
            $parts = explode('/', (string) $key);

            if (count($parts) !== 2 || trim($parts[0]) === '' || ! ctype_digit($parts[1])) {
                throw new InvalidArgumentException(
                    "Заказ должен быть в виде «номер/год», получено: {$key}"
                );
            }

            $keys[] = [trim($parts[0]), (int) $parts[1]];
        }

        return $keys;
    }
}
