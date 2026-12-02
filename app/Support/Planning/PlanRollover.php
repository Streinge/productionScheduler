<?php

namespace App\Support\Planning;

use App\Enums\ProductivityMode;
use App\Models\ProductionOrder;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\FinishingWorkday;
use App\Support\Seamstresses\SeamstressCapacity;
use App\Support\Seamstresses\ShiftsRunOutException;
use App\Support\WorkShift;
use Carbon\CarbonImmutable;

/** Движение незакрытой очереди вслед за сегодняшним днём, без записи в БД. */
final class PlanRollover
{
    /** Конец сегодняшней рабочей смены, в выходной — ближайшей следующей. */
    public function minimumEnd(WorkshopSection $section, CarbonImmutable $now, ?SeamstressCapacity $capacity = null): CarbonImmutable
    {
        return WorkShift::endOf($this->align($section, WorkShift::startOf($now), $capacity));
    }

    /**
     * Поправка уже сохранённого снимка: не импортирует заказы, не читает цены,
     * не переписывает версии. Сохраняет длительности ожидающих заказов и хвостов.
     *
     * @param array<string, array<string, mixed>> $contents
     * @return array<string, array<string, mixed>>
     */
    public function apply(array $contents, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $sections = app(DepartmentMap::class)->workingSections()->keyBy('id');
        $stored = ProductionOrder::query()->whereIn('id', array_keys($contents))->get()->keyBy('id');
        $closed = $stored->filter(fn (ProductionOrder $order) => $order->closed_at !== null || $order->archived_at !== null)->keys()->flip();
        $contents = array_filter($contents, fn (array $line) => ! $closed->has($line['productionOrderId'] ?? 0));
        foreach ($contents as $key => $line) {
            $order = $stored->get($line['productionOrderId'] ?? 0);
            if ($order === null) {
                continue;
            }
            if (($line['manualSchedule'] ?? null) !== null
                && ($order->manual_start_at === null || (int) ($line['manualScheduleVersion'] ?? 0) !== (int) $order->manual_schedule_version)) {
                $contents[$key] = array_replace($line, $line['automaticSchedule'] ?? []);
                $contents[$key]['manualSchedule'] = null;
                unset($contents[$key]['automaticSchedule']);
            }
            if (array_key_exists('manualScheduleVersion', $line) || (int) $order->manual_schedule_version !== 0) {
                $contents[$key]['manualScheduleVersion'] = (int) $order->manual_schedule_version;
            }
        }

        $capacity = null;
        if (app(ProductivityModeSetting::class)->current() === ProductivityMode::Seamstresses) {
            $from = collect($contents)->pluck('sewingStartAt')->filter()->min();
            $capacity = SeamstressCapacity::fromDatabase($from ? CarbonImmutable::parse($from)->min($now)->startOfDay() : $now->startOfDay());
        }

        foreach (collect($contents)->groupBy('workshopSectionId', preserveKeys: true) as $sectionId => $queue) {
            $section = $sections->get($sectionId);
            if ($section === null) {
                continue; // «Распределение» не является очередью работающего участка.
            }

            $previousEnd = null;
            $currentReserved = false;
            $ordered = $queue->whereNotNull('position')->sortBy('position');
            foreach ($ordered as $key => $line) {
                if (! isset($line['sewingStartAt'], $line['sewingEndAt'])) {
                    continue;
                }
                $start = CarbonImmutable::parse($line['sewingStartAt']);
                $end = CarbonImmutable::parse($line['sewingEndAt']);
                $newStart = $start;
                $newEnd = $end;
                if (($line['manualSchedule'] ?? null) !== null) {
                    $previousEnd = $end;
                    $currentReserved = $currentReserved || $end->gte($now);
                    continue;
                }
                if ($previousEnd !== null && $start->lt($previousEnd)) {
                    $newStart = $this->align($section, $previousEnd, $capacity);
                    $newEnd = $this->addMinutes($section, $newStart, $this->minutes($section, $start, $end, $capacity), $capacity);
                }
                if (! $currentReserved && $newStart->lte($now)) {
                    $minimum = $this->minimumEnd($section, $now, $capacity);
                    $nextManual = $ordered->first(fn (array $next) => $next['position'] > $line['position'] && ($next['manualSchedule'] ?? null) !== null);
                    if ($nextManual !== null) {
                        $minimum = $minimum->min(CarbonImmutable::parse($nextManual['sewingStartAt']));
                    }
                    $newEnd = $newEnd->max($minimum);
                }

                if (! $newStart->equalTo($start) || ! $newEnd->equalTo($end)) {
                    $contents[$key]['sewingStartAt'] = $newStart->toIso8601String();
                    $contents[$key]['sewingEndAt'] = $newEnd->toIso8601String();
                    if (isset($line['readyAt'])) {
                        $contents[$key]['readyAt'] = isset($line['finishingDays'])
                            ? FinishingWorkday::finishAt($newEnd->toIso8601String(), (float) $line['finishingDays'])
                            : WorkShift::addMinutes($newEnd, $this->minutes($section, $end, CarbonImmutable::parse($line['readyAt']), null), $section->schedule)->toIso8601String();
                    }
                }
                $previousEnd = $newEnd;
                $currentReserved = $currentReserved || $newEnd->gte($now);
            }
        }

        return $contents;
    }

    private function working(WorkshopSection $section, CarbonImmutable $day, ?SeamstressCapacity $capacity): bool
    {
        return $capacity !== null && $capacity->hasSeamstresses($section->id)
            ? $capacity->on($section->id, $day) > 0
            : WorkShift::isWorkingDay($day, $section->schedule);
    }

    private function align(WorkshopSection $section, CarbonImmutable $moment, ?SeamstressCapacity $capacity): CarbonImmutable
    {
        for ($day = 0; $day < 3660; $day++) {
            if ($this->working($section, $moment, $capacity) && $moment->lt(WorkShift::endOf($moment))) {
                return $moment->max(WorkShift::startOf($moment));
            }
            $moment = WorkShift::startOf($moment->addDay());
        }
        throw new ShiftsRunOutException($section->id);
    }

    private function minutes(WorkshopSection $section, CarbonImmutable $start, CarbonImmutable $end, ?SeamstressCapacity $capacity): float
    {
        $seconds = 0;
        for ($day = $start->startOfDay(); $day->lt($end); $day = $day->addDay()) {
            if ($this->working($section, $day, $capacity)) {
                $from = $start->max(WorkShift::startOf($day));
                $to = $end->min(WorkShift::endOf($day));
                if ($to->gt($from)) {
                    $seconds += $from->diffInSeconds($to);
                }
            }
        }
        return $seconds / 60;
    }

    private function addMinutes(WorkshopSection $section, CarbonImmutable $start, float $minutes, ?SeamstressCapacity $capacity): CarbonImmutable
    {
        $moment = $start;
        $left = $minutes * 60;
        while ($left > 0) {
            $moment = $this->align($section, $moment, $capacity);
            $used = min($left, $moment->diffInSeconds(WorkShift::endOf($moment)));
            $moment = $moment->addSeconds((int) round($used));
            $left -= $used;
        }
        return $moment;
    }
}
