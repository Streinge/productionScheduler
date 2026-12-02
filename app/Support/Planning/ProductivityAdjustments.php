<?php

namespace App\Support\Planning;

use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionProductivityAdjustment;
use App\Support\DepartmentMap;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Поправка директора к производительности пошива рабочего участка.
 *
 * Процент прибавляется к расчётной производительности пошива: +10 — участок
 * шьёт на десятую быстрее, чем по табелю, -15 — медленнее. Хвост заказа
 * (фурнитура и упаковка) считается процентом от длительности пошива, поэтому
 * следует за поправкой сам.
 *
 * Правила — какие участки, какие пределы, как пишется новое значение — живут
 * в одном месте: их используют и сборка плана, и экран директора.
 */
final class ProductivityAdjustments
{
    public const MIN_PERCENT = -50;

    public const MAX_PERCENT = 50;

    public function __construct(private readonly DepartmentMap $departments) {}

    /**
     * Во сколько раз поправка меняет производительность: +10 % → 1.1.
     */
    public static function factor(float $percent): float
    {
        return 1 + $percent / 100;
    }

    /**
     * Действующие поправки: участок → процент. Участка без поправки в списке нет.
     *
     * @return array<int, float>
     */
    public function actual(): array
    {
        return WorkshopSectionProductivityAdjustment::query()
            ->where('is_actual', true)
            ->pluck('percent', 'workshop_section_id')
            ->map(fn (string $percent) => (float) $percent)
            ->all();
    }

    public function actualFor(WorkshopSection $section): ?float
    {
        return $this->actual()[$section->id] ?? null;
    }

    /**
     * Новое значение — новая строка, прежняя перестаёт быть действующей.
     *
     * Совпало с действующим — не пишется ничего: иначе каждое сохранение
     * экрана плодило бы строки, и история перестала бы отвечать на вопрос
     * «когда это поменяли». Участок без поправки считается участком с нулём:
     * ноль туда не пишется, иначе экран с нулями в полях заводил бы по строке
     * на каждый участок при первом же сохранении.
     *
     * @return bool  записана ли новая строка
     *
     * @throws InvalidArgumentException  участок не рабочий или процент вне пределов
     */
    public function set(WorkshopSection $section, float $percent, User $enteredBy): bool
    {
        $this->guardSection($section);
        $this->guardPercent($percent);

        $percent = round($percent, 2);

        if (($this->actualFor($section) ?? 0.0) === $percent) {
            return false;
        }

        DB::transaction(function () use ($section, $percent, $enteredBy) {
            // Сначала гасим прежнюю: частичный уникальный индекс не пустит
            // вторую действующую строку участка даже на мгновение.
            $section->productivityAdjustments()
                ->where('is_actual', true)
                ->update(['is_actual' => false]);

            $adjustment = $section->productivityAdjustments()->make(['percent' => $percent]);
            $adjustment->is_actual = true;
            $adjustment->entered_by_id = $enteredBy->id;
            $adjustment->save();
        });

        return true;
    }

    private function guardSection(WorkshopSection $section): void
    {
        $working = $this->departments->workingSections()
            ->contains(fn (WorkshopSection $candidate) => $candidate->is($section));

        if (! $working) {
            throw new InvalidArgumentException(
                "Поправка задаётся только рабочим участкам, а «{$section->name}» не рабочий."
            );
        }
    }

    private function guardPercent(float $percent): void
    {
        if ($percent < self::MIN_PERCENT || $percent > self::MAX_PERCENT) {
            throw new InvalidArgumentException(sprintf(
                'Поправка должна быть от %d до %d %%, получено %s.',
                self::MIN_PERCENT,
                self::MAX_PERCENT,
                $percent
            ));
        }
    }
}
