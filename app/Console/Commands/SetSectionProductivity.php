<?php

namespace App\Console\Commands;

use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Planning\SectionProductivity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sections:productivity')]
#[Description('Спрашивает среднюю производительность за смену по каждому рабочему участку')]
class SetSectionProductivity extends Command
{
    private SectionProductivity $productivity;

    public function handle(DepartmentMap $departments, SectionProductivity $productivity): int
    {
        $this->productivity = $productivity;

        $sections = $departments->workingSections();

        $this->info('Средняя производительность за смену. Enter — оставить как есть.');
        $this->newLine();

        $changed = 0;

        foreach ($sections as $section) {
            foreach ($productivity->operationsOf($section) as $operation) {
                $changed += $this->askOperation($section, $operation);
            }
        }

        $this->newLine();
        $this->summary($sections);
        $this->info($changed === 0 ? 'Ничего не изменено' : "Изменено значений: {$changed}");

        return self::SUCCESS;
    }

    /**
     * Спрашивает одну операцию участка и возвращает 1, если значение изменилось.
     */
    private function askOperation(WorkshopSection $section, ProductivityOperation $operation): int
    {
        $current = WorkshopSectionAverageProductivity::getProductivityBySectionId($section->id, $operation);
        $current = $current === null ? null : (int) $current;

        $answer = $this->askValue(
            $this->title($section, $operation),
            $current,
            $this->productivity->allowsZero($section, $operation)
        );

        if ($answer === null || $answer === $current) {
            return 0;
        }

        $this->productivity->set($section, $operation, $answer);

        return 1;
    }

    /**
     * Спрашивает число, пока не получит осмысленный ответ.
     *
     * null означает «оставить как есть»: пустой ввод при незаполненной
     * операции. Отрицательные не принимаются, ноль — только у пошива доп.
     * участка («участок закрыт»): на остальные значения потом делят.
     */
    private function askValue(string $title, ?int $current, bool $zeroAllowed): ?int
    {
        while (true) {
            $answer = $this->ask($title, $current === null ? null : (string) $current);

            if ($answer === null || trim((string) $answer) === '') {
                return null;
            }

            $answer = trim((string) $answer);

            if (ctype_digit($answer) && ((int) $answer > 0 || $zeroAllowed)) {
                return (int) $answer;
            }

            $this->error($zeroAllowed ? '  Нужно целое число, не меньше нуля' : '  Нужно целое число больше нуля');
        }
    }

    private function title(WorkshopSection $section, ProductivityOperation $operation): string
    {
        if ($operation === ProductivityOperation::Sewing) {
            return sprintf(
                '%s — %s (%s)',
                $section->workshop->name,
                $section->name,
                $section->productivity_unit->label()
            );
        }

        return sprintf(
            '%s — %s — %s (%s)',
            $section->workshop->name,
            $section->name,
            $operation->label(),
            $this->productivity->measureOf($operation)->label()
        );
    }

    /**
     * @param  iterable<WorkshopSection>  $sections
     */
    private function summary(iterable $sections): void
    {
        $rows = [];

        foreach ($sections as $section) {
            foreach ($this->productivity->operationsOf($section) as $operation) {
                $actual = $this->productivity->actual($section, $operation);

                $rows[] = [
                    $section->workshop->name,
                    $section->name,
                    $operation->label(),
                    $actual === null ? 'не задана' : $actual->productivity,
                    $operation === ProductivityOperation::Sewing
                        ? $section->productivity_unit->label()
                        : $this->productivity->measureOf($operation)->label(),
                    $actual?->updated_head_production_at?->format('Y-m-d') ?? ''
                ];
            }
        }

        $this->table(['Цех', 'Участок', 'Операция', 'Значение', 'Единица', 'Проставлена'], $rows);
    }
}
