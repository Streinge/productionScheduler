<?php

namespace App\Support;

use App\Models\WorkshopSectionAverageProductivity;
use App\Enums\WorkshopSectionSchedule;
use App\Models\WorkshopSection;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use App\Enums\PostSewingOperation;


class ProductionTimeCalculator
{
     /**
     * Прибавляет к дате вычисленное количество рабочих дней (если пятидневка - без суббот и воскресений).
     *
     * @param  string  $startDateTime  Дата и время в формате 'Y-m-d H:i:s', например '2026-09-18 14:30:00'
     * @param  int     $sewingCost      Стоимость пошива одного изделия
     * @param  int     $quantity      Количество изделий в заказе
     * @return string             Дата и время в формате 'Y-m-d H:i:s'
     *
     * @throws InvalidFormatException  Если строка не соответствует формату 'Y-m-d H:i:s'
     */
    public static function getSewingFinishDateTime(
        int $workshopSectionId,
        float $allSewingCost,
        string $startDateTime
        ): string {

        return self::getSewingFinishDateTimeByProductivity(
            $workshopSectionId,
            $allSewingCost,
            self::getProductivity($workshopSectionId),
            $startDateTime
        );
    }

    /**
     * То же, но производительность задана явно.
     *
     * Нужна «Распределению»: своей строки в справочнике производительностей у
     * него нет, его заказы считаются по средней пяти пошивных участков.
     */
    public static function getSewingFinishDateTimeByProductivity(
        int $workshopSectionId,
        float $allSewingCost,
        int $productivity,
        string $startDateTime
        ): string {

        return self::finishAt(
            WorkshopSection::getScheduleById($workshopSectionId),
            self::getSewingTimeInDaysByProductivity($allSewingCost, $productivity),
            $startDateTime
        );
    }

    /**
     * Конец пошива по известному графику: без обращений к базе.
     *
     * Такой вариант нужен сборке плана — она уже держит участки в памяти, а
     * запрос графика на каждый заказ стоил сотни лишних обращений.
     */
    public static function finishAt(
        WorkshopSectionSchedule $schedule,
        float $productionTimeInDays,
        string $startDateTime
        ): string {

        // Работа идёт только в часы смены (решение пользователя 2026-10-02):
        // смена длиной в рабочий день, ночи и выходные в счёт не идут.
        $productionTime = WorkShift::addMinutes(
            CarbonImmutable::parse($startDateTime),
            $productionTimeInDays * WorkShift::minutes(),
            $schedule
        );

        return $productionTime->toIso8601String();
    }

    /**
     * Чистое время пошива в сменах: стоимость заказа, делённая на мощность участка.
     *
     * Календарь сюда не входит — это длительность работы, а не отрезок на оси
     * времени. Хвост заказа (фурнитура и упаковка) считается долей именно от
     * неё, иначе на пятидневке выходные раздували бы упаковку.
     *
     * @throws \RuntimeException если у участка нет актуальной производительности
     */
    public static function getSewingTimeInDays(int $workshopSectionId, float $allSewingCost): float
    {
        return self::getSewingTimeInDaysByProductivity(
            $allSewingCost,
            self::getProductivity($workshopSectionId)
        );
    }

    public static function getSewingTimeInDaysByProductivity(float $allSewingCost, int $productivity): float
    {
        return round($allSewingCost / $productivity, 2);
    }

    public static function getSewingTimeInMinutes(int $workshopSectionId, float $allSewingCost): int
    {
        return self::getSewingTimeInMinutesByProductivity(
            $allSewingCost,
            self::getProductivity($workshopSectionId)
        );
    }

    public static function getSewingTimeInMinutesByProductivity(float $allSewingCost, int $productivity): int
    {
        return (int) round(self::getSewingTimeInDaysByProductivity($allSewingCost, $productivity) * WorkShift::minutes());
    }

    /**
     * @throws \RuntimeException если у участка нет актуальной производительности
     */
    private static function getProductivity(int $workshopSectionId): int
    {
        $productivity = WorkshopSectionAverageProductivity::getProductivityBySectionId($workshopSectionId);

        if (! $productivity) {
            throw new \RuntimeException("Нет актуальной продуктивности для участка {$workshopSectionId}");
        }

        return (int) $productivity;
    }

    public static function getReadyAtDateTime(int $workshopSectionId, string $sewingFinishDateTime,  PostSewingTime $additionalTime): string
    {
        return self::readyAt(
            WorkshopSection::getScheduleById($workshopSectionId),
            $sewingFinishDateTime,
            $additionalTime
        );
    }

    /** Готовность по известному графику: без обращений к базе. */
    public static function readyAt(
        WorkshopSectionSchedule $schedule,
        string $sewingFinishDateTime,
        PostSewingTime $additionalTime
        ): string {

        // Хвост тоже идёт только в часы смены.
        return WorkShift::addMinutes(
            CarbonImmutable::parse($sewingFinishDateTime),
            $additionalTime->total(),
            $schedule
        )->toIso8601String();
    }

}
