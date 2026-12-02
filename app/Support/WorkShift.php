<?php

namespace App\Support;

use App\Enums\WorkshopSectionSchedule;
use Carbon\CarbonImmutable;

/**
 * Смена — это рабочий день, всегда с 08:00 до 20:00 (решение пользователя
 * 2026-10-02: «смена и день — одно и то же, всегда с 8 до 20; остальное время
 * мы не работаем, ничего не может идти»). Пошив и хвост идут только в эти
 * часы: не уложился до 20:00 — продолжение в 08:00 следующего рабочего дня.
 *
 * Часы берутся из config/plan.php (`PLAN_SHIFT_FROM` / `PLAN_SHIFT_TO`) —
 * те же, что размечают шкалу на экране.
 */
final class WorkShift
{
    private const DEFAULT_FROM = 8;
    private const DEFAULT_TO = 20;

    public static function from(): int
    {
        [$from] = self::hours();

        return $from;
    }

    public static function to(): int
    {
        [, $to] = self::hours();

        return $to;
    }

    public static function minutes(): int
    {
        return (self::to() - self::from()) * 60;
    }

    /**
     * Рабочий ли день у участка. `null` — график не задан (решает табель):
     * рабочим считается любой день.
     */
    public static function isWorkingDay(CarbonImmutable $day, ?WorkshopSectionSchedule $schedule): bool
    {
        return $schedule !== WorkshopSectionSchedule::Weekdays || ! $day->isWeekend();
    }

    public static function startOf(CarbonImmutable $day): CarbonImmutable
    {
        return $day->startOfDay()->addHours(self::from());
    }

    public static function endOf(CarbonImmutable $day): CarbonImmutable
    {
        return $day->startOfDay()->addHours(self::to());
    }

    /** Рабочие минуты между точными ручными границами; ночь не увеличивает хвост. */
    public static function minutesBetween(CarbonImmutable $start, CarbonImmutable $end, ?WorkshopSectionSchedule $schedule): int
    {
        $seconds = 0;
        for ($day = $start->startOfDay(); $day->lt($end); $day = $day->addDay()) {
            if (! self::isWorkingDay($day, $schedule)) {
                continue;
            }
            $from = $start->max(self::startOf($day));
            $to = $end->min(self::endOf($day));
            if ($to->gt($from)) {
                $seconds += $from->diffInSeconds($to);
            }
        }
        return (int) round($seconds / 60);
    }

    /**
     * Ближайший рабочий момент: внутри смены — он сам, до смены — её начало,
     * после смены или в выходной — начало следующей рабочей смены.
     */
    public static function align(CarbonImmutable $moment, ?WorkshopSectionSchedule $schedule): CarbonImmutable
    {
        for ($day = 0; $day < 14; $day++) {
            if (self::isWorkingDay($moment, $schedule)) {
                if ($moment < self::startOf($moment)) {
                    return self::startOf($moment);
                }

                if ($moment < self::endOf($moment)) {
                    return $moment;
                }
            }

            $moment = self::startOf($moment->addDay());
        }

        throw new \RuntimeException('Нет рабочих дней две недели подряд');
    }

    /**
     * Момент, когда кончится работа длиной `$minutes` рабочих минут, начатая
     * в `$moment`. Ночи и выходные в счёт не идут.
     */
    public static function addMinutes(
        CarbonImmutable $moment,
        float $minutes,
        ?WorkshopSectionSchedule $schedule
    ): CarbonImmutable {
        if ($minutes <= 0) {
            return $moment;
        }

        $moment = self::align($moment, $schedule);
        $left = $minutes * 60;

        while (true) {
            $available = $moment->diffInSeconds(self::endOf($moment));

            if ($left <= $available) {
                return $moment->addSeconds((int) round($left));
            }

            $left -= $available;
            $moment = self::align(self::endOf($moment), $schedule);
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function hours(): array
    {
        $from = min(max((int) config('plan.shift.from', self::DEFAULT_FROM), 0), 23);
        $to = min(max((int) config('plan.shift.to', self::DEFAULT_TO), 1), 24);

        return $to > $from ? [$from, $to] : [self::DEFAULT_FROM, self::DEFAULT_TO];
    }
}
