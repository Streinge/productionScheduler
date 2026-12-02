<?php

namespace App\Support\Seamstresses;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;

final class SeamstressShifts
{
    /**
     * Отметка смены вышивальщицы в табеле (решение пользователя 2026-10-02):
     * у неё в ячейке не сумма, а «смена есть» — 1 или пусто — 0.
     */
    public const SHIFT_MARK = '1.00';

    public static function isEmbroiderer(Seamstress $seamstress): bool
    {
        $section = $seamstress->workshopSection;

        return $section !== null
            && $section->name === DepartmentMap::EMBROIDERY_TARGET[1]
            && $section->workshop?->name === DepartmentMap::EMBROIDERY_TARGET[0];
    }

    public static function isReady(Seamstress $seamstress): bool
    {
        return $seamstress->workshop_section_id !== null
            && ($seamstress->monthly_salary !== null || self::isEmbroiderer($seamstress))
            && $seamstress->schedule !== null
            && ($seamstress->schedule !== WorkshopSectionSchedule::TwoByTwo || $seamstress->schedule_anchor_date !== null);
    }

    public static function worksOn(Seamstress $seamstress, CarbonImmutable $date): bool
    {
        if ($seamstress->schedule === WorkshopSectionSchedule::Weekdays) {
            return $date->isWeekday();
        }

        $anchor = CarbonImmutable::parse($seamstress->schedule_anchor_date->format('Y-m-d'));
        $days = (int) round($anchor->diffInDays($date->startOfDay(), false));

        return (($days % 4) + 4) % 4 < 2;
    }

    public static function shiftAmount(Seamstress $seamstress): string
    {
        if (self::isEmbroiderer($seamstress)) {
            return self::SHIFT_MARK;
        }

        $shifts = (int) config('plan.timesheet.shifts_per_month.'.$seamstress->schedule->value);

        return number_format((float) $seamstress->monthly_salary / $shifts, 2, '.', '');
    }

    public static function amountOn(Seamstress $seamstress, CarbonImmutable $date): string
    {
        return self::worksOn($seamstress, $date) ? self::shiftAmount($seamstress) : '0.00';
    }
}
