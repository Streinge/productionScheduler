<?php

namespace App\Support\Planning;

use App\Models\ProductionOrder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Ручной порядок заказов в очереди участка.
 *
 * По умолчанию очередь строится по дате создания заказа в 1С. Как только
 * начальник производства вставил заказ в середину, участок получает явные
 * номера, и дальше порядок держат они. Заказы, приехавшие позже, номеров не
 * имеют и встают в конец — ровно как требует постановка.
 */
final class QueuePositions
{
    /** Шаг нумерации: с запасом, чтобы номера читались глазами. */
    public const STEP = 10;

    /**
     * Ключ сортировки очереди участка.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function sortKey(ProductionOrder $order): array
    {
        return [
            $order->queue_position ?? PHP_INT_MAX,
            $order->approved_by_manager_at?->getTimestamp() ?? 0,
            $order->id
        ];
    }

    /**
     * Применяет переносы по одному, в порядке списка: сначала участок, потом
     * место в очереди, если оно указано.
     *
     * Именно по одному: место каждого переноса экран считал по раскладке после
     * предыдущих. Если сначала перевести на новые участки все заказы разом, а
     * потом расставлять места, заказ второго переноса уже стоит в очереди по
     * своей дате, и «последнее место» первого оказывается не последним
     * (найдено 2026-09-27: второй заказ в конец Ленинского сдвигал первый).
     *
     * Номера получают все заказы задетого участка: половинчатая нумерация
     * означала бы, что часть очереди держится на датах, а часть — на номерах,
     * и порядок зависел бы от того, что с чем сравнивают.
     *
     * @param  EloquentCollection<int, ProductionOrder>  $orders
     * @param  Collection<int, array<string, mixed>>  $moves
     */
    public function apply(EloquentCollection $orders, Collection $moves): void
    {
        foreach ($moves as $move) {
            $moved = $orders->firstWhere('id', $move['productionOrderId']);

            if ($moved === null) {
                continue;
            }

            $moved->workshop_section_id = (int) $move['workshopSectionId'];

            if (($move['position'] ?? null) !== null) {
                $this->place($orders, $moved, (int) $move['position']);
            }
        }
    }

    /**
     * @param  EloquentCollection<int, ProductionOrder>  $orders
     */
    private function place(EloquentCollection $orders, ProductionOrder $moved, int $position): void
    {
        $queue = $orders
            ->filter(fn (ProductionOrder $order) => $order->workshop_section_id === $moved->workshop_section_id)
            ->reject(fn (ProductionOrder $order) => $order->is($moved))
            ->sortBy(fn (ProductionOrder $order) => self::sortKey($order))
            ->values();

        $position = max(0, min($position, $queue->count()));

        $queue->splice($position, 0, [$moved]);

        $queue->each(function (ProductionOrder $order, int $index) {
            $order->queue_position = ($index + 1) * self::STEP;
        });
    }
}
