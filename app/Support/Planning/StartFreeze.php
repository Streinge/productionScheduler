<?php

namespace App\Support\Planning;

use App\Enums\WorkshopSectionSchedule;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class StartFreeze
{
    public const MOVE_FROZEN = 'Заказ уже запущен в работу — переносить его нельзя';

    public const BEFORE_FROZEN = 'Перед заказами, запущенными в работу, ставить нельзя';

    /** @var array<int, CarbonImmutable> */
    private array $boundaries = [];

    public function __construct(private readonly DepartmentMap $departments) {}

    public function shifts(): int
    {
        return max(0, (int) config('plan.mesz_shifts'));
    }

    public function appliesTo(?User $user): bool
    {
        return config('plan.started_order_lock_enabled', false)
            && $this->shifts() > 0 && ! ($user?->isDirector() ?? false);
    }

    public function boundary(WorkshopSection $section, CarbonImmutable $now): CarbonImmutable
    {
        if (isset($this->boundaries[$section->id])) {
            return $this->boundaries[$section->id];
        }

        $day = $now->startOfDay();
        $counted = 0;

        while (true) {
            if ($this->isWorkingDay($section, $day)) {
                $counted++;

                if ($counted === $this->shifts()) {
                    return $this->boundaries[$section->id] = $day;
                }
            }

            $day = $day->addDay();
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $contents
     * @param  int[]  $except
     * @return int[]
     */
    public function frozenIds(array $contents, CarbonImmutable $now, array $except = []): array
    {
        if (! config('plan.started_order_lock_enabled', false) || $this->shifts() === 0) {
            return [];
        }

        $sections = $this->departments->workingSections()->keyBy('id');
        $ids = [];

        foreach ($contents as $line) {
            $id = $line['productionOrderId'] ?? null;
            $start = $line['sewingStartAt'] ?? null;
            $section = $sections->get($line['workshopSectionId'] ?? 0);

            if ($id === null || $start === null || $section === null || in_array($id, $except, true)) {
                continue;
            }

            $startAt = CarbonImmutable::parse($start);

            if ($startAt->lte($now) || $startAt->lt($this->boundary($section, $now))) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  int[]  $frozen
     * @param  Collection<int, array<string, mixed>>  $moves
     * @param  array<string, array<string, mixed>>  $contents
     */
    public function refusal(array $frozen, Collection $moves, array $contents): ?string
    {
        if (! config('plan.started_order_lock_enabled', false)) {
            return null;
        }

        if ($moves->contains(fn (array $move) => in_array((int) $move['productionOrderId'], $frozen, true))) {
            return self::MOVE_FROZEN;
        }

        $lastFrozen = [];
        $firstOther = [];

        foreach ($contents as $line) {
            $position = $line['position'] ?? null;

            if ($position === null) {
                continue;
            }

            $section = $line['workshopSectionId'];

            if (in_array($line['productionOrderId'] ?? null, $frozen, true)) {
                $lastFrozen[$section] = max($lastFrozen[$section] ?? 0, $position);
            } else {
                $firstOther[$section] = min($firstOther[$section] ?? PHP_INT_MAX, $position);
            }
        }

        foreach ($lastFrozen as $section => $position) {
            if (($firstOther[$section] ?? PHP_INT_MAX) < $position) {
                return self::BEFORE_FROZEN;
            }
        }

        return null;
    }

    private function isWorkingDay(WorkshopSection $section, CarbonImmutable $day): bool
    {
        return $section->schedule !== WorkshopSectionSchedule::Weekdays || $day->isWeekday();
    }
}
