<?php

namespace App\Support\Planning;

use App\Models\ProductionOrderArchive;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Закрытые заказы на диаграмме (решения пользователя 2026-09-30).
 *
 * Столбик — от начала пошива до фактического закрытия, без хвоста: готовность
 * закрытого заказа уже никого не интересует. Строка той же формы, что строка
 * плана, чтобы экран показал в подсказке те же данные заказа.
 */
final class ClosedOrders
{
    public function __construct(private readonly ProductionPlanBuilder $builder)
    {
    }

    /**
     * Факты, чей пошив задевает дни с `$from` по `$to` включительно.
     *
     * @return array<int, array<string, mixed>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ProductionOrderArchive::query()
            ->with(['productionOrder', 'workshopSection', 'closer'])
            ->where('sewing_end_at', '>=', $from->startOfDay())
            ->where('sewing_start_at', '<', $to->addDay()->startOfDay())
            ->orderBy('sewing_start_at')
            ->get()
            ->map(fn (ProductionOrderArchive $fact) => $this->closed(
                array_merge($this->builder->line($fact->productionOrder), [
                    'workshopSectionName' => $fact->workshopSection->name
                ]),
                (int) $fact->workshop_section_id,
                CarbonImmutable::parse($fact->sewing_start_at),
                CarbonImmutable::parse($fact->sewing_end_at),
                $fact->closer
            ))
            ->all();
    }

    /**
     * Заказы, закрытые на экране и ещё не сохранённые: строка берётся из
     * действующего плана, конец пошива — момент закрытия.
     *
     * @param  array<string, array<string, mixed>>  $contents  `contents_plan` действующего плана
     * @param  array<int, CarbonImmutable>  $closedAt
     * @return array<int, array<string, mixed>>
     */
    public function pending(array $contents, array $closedAt, User $user): array
    {
        $rows = [];

        foreach ($closedAt as $orderId => $moment) {
            $line = $contents[(string) $orderId] ?? null;

            if ($line === null) {
                continue;
            }

            $start = isset($line['sewingStartAt']) ? CarbonImmutable::parse($line['sewingStartAt']) : $moment;

            $rows[] = $this->closed($line, (int) $line['workshopSectionId'], $start->min($moment), $moment, $user);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function closed(
        array $line,
        int $sectionId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?User $closer
    ): array {
        return array_merge($line, [
            'isClosed' => true,
            'workshopSectionId' => $sectionId,
            'position' => null,
            'sewingStartAt' => $start->toIso8601String(),
            'sewingEndAt' => $end->toIso8601String(),
            'readyAt' => null,
            'closedAt' => $end->toIso8601String(),
            'closedByName' => $closer?->name
        ]);
    }
}
