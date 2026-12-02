<?php

namespace App\Support\OneC;

use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use InvalidArgumentException;

/**
 * Обратное соответствие: наш участок → что записать в «Подразделение» заказа 1С.
 *
 * Правило (решение пользователя 2026-09-26): «как в 1С записано, так и
 * делаем». Текущее значение 1С прогоняется через прямое соответствие
 * `DepartmentMap` — тем же кодом, что и импорт. Ведёт на наш участок — в 1С
 * ничего не пишем. Не ведёт — пишем значение, которое при импорте привело бы
 * на наш участок.
 *
 * Зачем сравнивать через прямое соответствие, а не по строке: одно значение
 * 1С может вести на разные участки — «Логотипы, печать, вышивка» ведёт и на
 * вышивку, и на логотипы, а «Цех Ленинский» ещё и на дополнительные пошивные
 * участки. Перезаписывать такое значение было бы нашей выдумкой.
 */
final class DepartmentWriteBack
{
    public function __construct(private readonly DepartmentMap $departments) {}

    /**
     * @param  string    $current    «Подразделение» заказа в 1С сейчас
     * @param  string[]  $workNames  названия номенклатуры из обеих табличных
     *                               частей — нужны правилу «Логотипов»
     * @return string|null           null — в 1С ничего менять не нужно
     *
     * @throws InvalidArgumentException  участок не рабочий и не «Распределение»
     */
    public function valueFor(WorkshopSection $section, string $current, array $workNames): ?string
    {
        $target = $this->canonical($section);

        if ($target === $current) {
            return null;
        }

        // Значение 1С и так приводит на наш участок — «как записано, так и делаем».
        if ($this->departments->resolve($current, $workNames)?->is($section)) {
            return null;
        }

        return $target;
    }

    /**
     * Значение 1С, которое ставится, если записывать всё-таки нужно.
     *
     * Вышивка и нанесение логотипов в 1С — одно подразделение: отдельных
     * значений для них там нет, и различает их только правило по названиям.
     *
     * @throws InvalidArgumentException
     */
    public function canonical(WorkshopSection $section): string
    {
        if ($section->is($this->departments->distributionSection())) {
            return DepartmentMap::FALLBACK[0];
        }

        foreach (DepartmentMap::MAP as $department => [$workshop, $name]) {
            if ($this->matches($section, $workshop, $name)) {
                return $department;
            }
        }

        foreach (DepartmentMap::EXTRA_SEWING as $department => $targets) {
            foreach ($targets as [$workshop, $name]) {
                if ($this->matches($section, $workshop, $name)) {
                    return $department;
                }
            }
        }

        foreach ([DepartmentMap::EMBROIDERY_TARGET, DepartmentMap::LOGO_TARGET] as [$workshop, $name]) {
            if ($this->matches($section, $workshop, $name)) {
                return DepartmentMap::LOGO_DEPARTMENT;
            }
        }

        throw new InvalidArgumentException(
            "Участку «{$section->name}» нет соответствия в 1С: заказы на него не планируются."
        );
    }

    private function matches(WorkshopSection $section, string $workshop, string $name): bool
    {
        return $section->name === $name && $section->workshop->name === $workshop;
    }
}
