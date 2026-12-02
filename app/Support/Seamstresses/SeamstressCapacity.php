<?php

namespace App\Support\Seamstresses;

use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use App\Support\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class SeamstressCapacity
{
    private const MAX_DAYS = 3660;

    /** @var array<int, array<string, float>> */
    private array $capacity = [];

    /** @var array<int, array{date: string, section: int}>  швея → её последняя ячейка */
    private array $last = [];

    /**
     * Участок в ячейке — куда швея переведена в этот день (решение
     * пользователя 2026-10-03); null — на своём базовом участке.
     *
     * @param  Collection<int, Seamstress>  $seamstresses
     * @param  array<int, array<string, array{amount: string, section: int|null}>>  $cells  швея → дата → ячейка
     */
    public function __construct(private readonly Collection $seamstresses, private readonly array $cells)
    {
        foreach ($this->seamstresses as $seamstress) {
            $days = $this->cells[$seamstress->id] ?? [];

            if ($days === []) {
                continue;
            }

            $date = max(array_keys($days));
            $this->last[$seamstress->id] = [
                'date' => $date,
                'section' => $days[$date]['section'] ?? $seamstress->workshop_section_id
            ];
        }
    }

    public static function fromDatabase(CarbonImmutable $from): self
    {
        $seamstresses = Seamstress::query()
            ->whereNotNull('workshop_section_id')
            ->with('workshopSection.workshop')
            ->get()
            ->filter(fn (Seamstress $seamstress) => SeamstressShifts::isReady($seamstress))
            ->values();

        $cells = [];

        SeamstressTimesheetDay::query()
            ->whereIn('seamstress_id', $seamstresses->pluck('id'))
            ->where('work_date', '>=', $from->format('Y-m-d'))
            ->get(['seamstress_id', 'work_date', 'amount', 'workshop_section_id'])
            ->each(function (SeamstressTimesheetDay $day) use (&$cells) {
                $cells[$day->seamstress_id][$day->work_date] = [
                    'amount' => $day->amount,
                    'section' => $day->workshop_section_id
                ];
            });

        return new self($seamstresses, $cells);
    }

    /**
     * На участке есть швеи — по базовому участку или переводом хоть на один
     * день табеля.
     */
    public function hasSeamstresses(int $sectionId): bool
    {
        if ($this->seamstresses->contains('workshop_section_id', $sectionId)) {
            return true;
        }

        foreach ($this->cells as $days) {
            foreach ($days as $cell) {
                if ($cell['section'] === $sectionId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Где швея в этот день. Есть ячейка — участок ячейки (пусто — базовый).
     * Дальше последней ячейки — там, куда её поставили последней: перевод
     * действует, пока его не отменят (решение пользователя 2026-10-03).
     */
    public function sectionOf(Seamstress $seamstress, string $date): int
    {
        if (isset($this->cells[$seamstress->id][$date])) {
            return $this->cells[$seamstress->id][$date]['section'] ?? $seamstress->workshop_section_id;
        }

        $last = $this->last[$seamstress->id] ?? null;

        return $last !== null && $date > $last['date'] ? $last['section'] : $seamstress->workshop_section_id;
    }

    public function on(int $sectionId, CarbonImmutable $date): float
    {
        $key = $date->format('Y-m-d');

        return $this->capacity[$sectionId][$key] ??= $this->seamstresses
            ->filter(fn (Seamstress $seamstress) => $this->sectionOf($seamstress, $key) === $sectionId)
            ->sum(fn (Seamstress $seamstress) => (float) ($this->cells[$seamstress->id][$key]['amount']
                ?? SeamstressShifts::amountOn($seamstress, $date)));
    }

    /**
     * У участка нет ни одной смены с `$from` по `$to` включительно — участок
     * закрыт: швеи переведены на основной (решение пользователя 2026-10-03).
     */
    public function isEmpty(int $sectionId, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        for ($date = $from->startOfDay(); $date->lte($to); $date = $date->addDay()) {
            if ($this->on($sectionId, $date) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * `$perShift` — мощность рабочего дня задана, а табель говорит только,
     * работает ли участок: так считается вышивка (решение пользователя
     * 2026-10-02) — день с отметкой хоть одной вышивальщицы даёт среднюю
     * производительность участка, сколько бы их ни вышло.
     *
     * Работа идёт только в часы смены (решение пользователя 2026-10-02):
     * мощность дня — это мощность смены 08:00–20:00, ночь в счёт не идёт.
     * Начало пошива — первый рабочий момент в день, где мощность есть.
     *
     * @return array{start: string, end: string, shifts: float}
     */
    public function sew(int $sectionId, float $cost, string $startAt, ?float $perShift = null): array
    {
        $moment = WorkShift::align(CarbonImmutable::parse($startAt), null);
        $shiftSeconds = WorkShift::minutes() * 60;
        $left = $cost;
        $shifts = 0.0;
        $start = null;

        if ($left <= 0) {
            return ['start' => $moment->toIso8601String(), 'end' => $moment->toIso8601String(), 'shifts' => 0.0];
        }

        for ($day = 0; $day < self::MAX_DAYS; $day++) {
            $capacity = $this->on($sectionId, $moment);

            if ($perShift !== null) {
                $capacity = $capacity > 0 ? $perShift : 0.0;
            }

            if ($capacity <= 0) {
                $moment = WorkShift::startOf($moment->addDay());

                continue;
            }

            $start ??= $moment;
            $share = $moment->diffInSeconds(WorkShift::endOf($moment)) / $shiftSeconds;

            if ($capacity * $share >= $left) {
                $part = $left / $capacity;

                return [
                    'start' => $start->toIso8601String(),
                    'end' => $moment->addSeconds((int) round($part * $shiftSeconds))->toIso8601String(),
                    'shifts' => $shifts + $part
                ];
            }

            $left -= $capacity * $share;
            $shifts += $share;
            $moment = WorkShift::startOf($moment->addDay());
        }

        throw new ShiftsRunOutException($sectionId);
    }
}
