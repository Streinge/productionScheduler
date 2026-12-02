<?php

namespace App\Support\Planning;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Средняя производительность участка за смену.
 *
 * Один и тот же набор правил нужен и консольной команде `sections:productivity`,
 * и экрану начальника производства: какие операции спрашивать у участка, чем
 * они меряются и как пишется новое значение. Две копии этих правил разъехались
 * бы молча, а на эти числа потом делят.
 */
final class SectionProductivity
{
    /** @var Collection<int, WorkshopSection>|null */
    private ?Collection $sewingSections = null;

    /** @var array<int, int>|null */
    private ?array $extraMains = null;

    public function __construct(private readonly DepartmentMap $departments) {}

    /**
     * Операции, которые задаются участку.
     *
     * Хвост заказа — фурнитура и упаковка — есть только у пошивных участков: у
     * вышивки и нанесения логотипов заказ заканчивается своей операцией.
     *
     * @return ProductivityOperation[]
     */
    public function operationsOf(WorkshopSection $section): array
    {
        return $this->hasTail($section)
            ? ProductivityOperation::cases()
            : [ProductivityOperation::Sewing];
    }

    public function hasTail(WorkshopSection $section): bool
    {
        $this->sewingSections ??= $this->departments->sewingSections()->keyBy('id');

        return $this->sewingSections->has($section->id);
    }

    /**
     * Ноль допустим только для пошива на доп. участке (Медицина, Парадка,
     * Шапки, Поток Коркино): он значит «участок закрыт», и его заказы уходят
     * на основной участок цеха (решение пользователя 2026-10-03). Основной
     * участок с нулём — это закрытый цех, такого не вводят; а на значение
     * делят.
     */
    public function allowsZero(WorkshopSection $section, ProductivityOperation $operation): bool
    {
        $this->extraMains ??= $this->departments->extraSewingMains();

        return $operation === ProductivityOperation::Sewing
            && isset($this->extraMains[$section->id]);
    }

    /** @return int[] доп. участки, явно закрытые нулём в любом режиме расчёта */
    public function closedExtraIds(): array
    {
        return WorkshopSectionAverageProductivity::query()
            ->whereIn('workshop_section_id', array_keys($this->departments->extraSewingMains()))
            ->where('operation', ProductivityOperation::Sewing)
            ->where('is_actual', true)
            ->where('productivity', 0)
            ->pluck('workshop_section_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Чем меряется операция.
     *
     * Фурнитура и упаковка задаются процентом от длительности пошива: своих
     * сдельных расценок за смену взять пока неоткуда, хотя схема их допускает.
     */
    public function measureOf(ProductivityOperation $operation): ProductivityMeasure
    {
        return $operation === ProductivityOperation::Sewing
            ? ProductivityMeasure::Cost
            : ProductivityMeasure::Percent;
    }

    public function actual(WorkshopSection $section, ProductivityOperation $operation): ?WorkshopSectionAverageProductivity
    {
        return WorkshopSectionAverageProductivity::actualFor($section->id, $operation);
    }

    /**
     * Новое значение — новая строка, прежняя перестаёт быть действующей.
     *
     * Порядок внутри транзакции существенен: частичный уникальный индекс
     * запрещает две действующие строки на пару «участок + операция», поэтому
     * сначала гасим старую и только потом заводим новую.
     */
    public function set(WorkshopSection $section, ProductivityOperation $operation, int $productivity): void
    {
        DB::transaction(function () use ($section, $operation, $productivity) {
            $section->averageProductivities()
                ->where('operation', $operation)
                ->where('is_actual', true)
                ->update(['is_actual' => false]);

            $section->averageProductivities()->create([
                'operation' => $operation,
                'measure' => $this->measureOf($operation),
                'productivity' => $productivity,
                'is_actual' => true,
                'updated_head_production_at' => now()->format('Y-m-d')
            ]);
        });
    }
}
