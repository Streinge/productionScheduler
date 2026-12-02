<?php

namespace App\Support\Import\OneC;

use Carbon\CarbonImmutable;

final class OneCValue
{
    public const DATE_SHIFT_YEARS = 2000;

    public const EMPTY_DATE = '2001-01-01';

    public const EMPTY_GUID = '00000000000000000000000000000000';

    public static function date(?string $raw): ?CarbonImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $stored = CarbonImmutable::parse($raw);

        if ($stored->format('Y-m-d') === self::EMPTY_DATE) {
            return null;
        }

        return $stored->subYears(self::DATE_SHIFT_YEARS);
    }

    /**
     * Дата в виде параметра для запроса к datetime-колонке 1С.
     *
     * Формат обязан быть именно таким: дата без разделителей, время с
     * двоеточиями. Тип datetime разбирает строку по языку сессии, а он в базе
     * 1С русский, и «4026-08-01 00:00:00» читается как день-месяц-год —
     * запрос молча возвращает ноль строк. Время без двоеточий («000000»)
     * SQL Server не принимает вовсе. Проверено на боевой копии базы.
     */
    public static function stamp(CarbonImmutable $date): string
    {
        return $date->addYears(self::DATE_SHIFT_YEARS)->format('Ymd H:i:s');
    }

    public static function guid(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $hex = strtolower(bin2hex($raw));

        return $hex === self::EMPTY_GUID ? null : $hex;
    }

    public static function flag(?string $raw): bool
    {
        if ($raw === null || $raw === '') {
            return false;
        }

        return ord($raw) === 1;
    }

    public static function text(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        return preg_replace('/\s+/u', ' ', trim($raw));
    }

    public static function amount(?string $raw): ?float
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return (float) $raw;
    }
}
