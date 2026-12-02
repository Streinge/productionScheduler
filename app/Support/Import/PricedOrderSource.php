<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Источник заказов с ценами из файлов цен (`OrderPricing`).
 *
 * Обёртка, а не вызов в импорте: заказ из 1С читают импорт, сравнение
 * «изменился ли заказ», «Перечитать из 1С», «Обновить заказ из 1С» и
 * подтверждение цены НПР — и все они обязаны видеть одни и те же цены.
 */
final class PricedOrderSource implements ProductionOrderSource
{
    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly OrderPricing $pricing
    ) {}

    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->priced($this->source->openOrders($from, $to));
    }

    public function ordersByKeys(array $keys): Collection
    {
        return $this->priced($this->source->ordersByKeys($keys));
    }

    /**
     * @param  Collection<int, SourceOrder>  $orders
     * @return Collection<int, SourceOrder>
     */
    private function priced(Collection $orders): Collection
    {
        return $orders->map(fn (SourceOrder $order) => $order->approvedBySalesHead ? $this->pricing->price($order) : $order)->values();
    }
}
