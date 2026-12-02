<?php

namespace App\Support\Seamstresses;

use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class TimesheetFiller
{
    private const CHUNK = 500;

    public function horizon(): CarbonImmutable
    {
        return now()->toImmutable()->startOfDay()->addMonths((int) config('plan.timesheet.horizon_months'));
    }

    public function extend(): int
    {
        return $this->fillUntil($this->horizon());
    }

    /**
     * @param  Collection<int, Seamstress>|null  $seamstresses
     */
    public function fillUntil(CarbonImmutable $until, ?Collection $seamstresses = null): int
    {
        $from = now()->toImmutable()->startOfDay();
        $stamp = now();
        $rows = [];
        $inserted = 0;

        $seamstresses ??= Seamstress::query()->whereNotNull('workshop_section_id')->with('workshopSection.workshop')->get();

        foreach ($seamstresses->filter(fn (Seamstress $seamstress) => SeamstressShifts::isReady($seamstress)) as $seamstress) {
            // Новые дни — на участке последнего дня табеля: перевод на Парадку
            // действует, пока его не отменят (решение пользователя 2026-10-03).
            $section = SeamstressTimesheetDay::query()
                ->where('seamstress_id', $seamstress->id)
                ->orderByDesc('work_date')
                ->value('workshop_section_id');

            for ($date = $from; $date->lte($until); $date = $date->addDay()) {
                $rows[] = [
                    'seamstress_id' => $seamstress->id,
                    'work_date' => $date->format('Y-m-d'),
                    'workshop_section_id' => $section,
                    'amount' => SeamstressShifts::amountOn($seamstress, $date),
                    'created_at' => $stamp,
                    'updated_at' => $stamp
                ];

                if (count($rows) === self::CHUNK) {
                    $inserted += SeamstressTimesheetDay::query()->insertOrIgnore($rows);
                    $rows = [];
                }
            }
        }

        if ($rows !== []) {
            $inserted += SeamstressTimesheetDay::query()->insertOrIgnore($rows);
        }

        return $inserted;
    }
}
