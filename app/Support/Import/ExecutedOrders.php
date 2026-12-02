<?php

namespace App\Support\Import;

use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Support\Planning\OrderClosings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Закрытие по отметке «Заказ исполнен» в 1С (решение пользователя
 * 2026-09-29: закрывать автоматически, временем импорта).
 *
 * Обычный импорт исполненные заказы не видит вовсе — отбор их отсекает, —
 * поэтому наши открытые пошивные заказы перечитываются из 1С по номеру и году.
 * Два документа с одним номером и годом (коллизии 02.03.2026) — закрываем,
 * только если исполнены оба: иначе неясно, о каком речь. «Выш»/«лог»
 * закрываются вместе с пошивным.
 */
final class ExecutedOrders
{
    public const KEYS_PER_QUERY = 500;

    public function __construct(private readonly OrderClosings $closings) {}

    /** @return int сколько пошивных заказов закрыто */
    public function close(ProductionOrderSource $source, CarbonImmutable $moment): int
    {
        $open = ProductionOrder::query()->inWork()->whereNull('parent_order_id')->get();

        if ($open->isEmpty()) {
            return 0;
        }

        // Пачками: у MS SQL предел 2100 параметров на запрос, на заказ их три.
        $fetched = $open
            ->map(fn (ProductionOrder $order) => [$order->order_number, $order->order_year])
            ->chunk(self::KEYS_PER_QUERY)
            ->flatMap(fn ($keys) => $source->ordersByKeys($keys->values()->all()));

        $executed = $open->filter(function (ProductionOrder $order) use ($fetched) {
            $lines = $fetched->filter(fn (SourceOrder $line) => $line->orderNumber === $order->order_number
                && $line->orderYear === $order->order_year);

            return $lines->isNotEmpty() && $lines->every(fn (SourceOrder $line) => $line->isExecuted);
        });

        if ($executed->isEmpty()) {
            return 0;
        }

        $internal = ProductionOrder::query()
            ->inWork()
            ->whereIn('parent_order_id', $executed->modelKeys())
            ->get();

        $orders = new EloquentCollection([...$executed->all(), ...$internal->all()]);
        $closedAt = $orders->mapWithKeys(fn (ProductionOrder $order) => [$order->id => $moment])->all();

        DB::transaction(fn () => $this->closings->record(
            ProductionPlan::query()->where('is_current', true)->first(),
            $orders,
            $closedAt,
            null
        ));

        return $executed->count();
    }
}
