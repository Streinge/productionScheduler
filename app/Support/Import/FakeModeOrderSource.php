<?php

namespace App\Support\Import;

use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class FakeModeOrderSource implements ProductionOrderSource
{
    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly float $unallocatedShare
    ) {}

    /**
     * @return Collection<int, SourceOrder>
     */
    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $orders = $this->source->openOrders($from, $to);

        $unallocatedCount = (int) round($orders->count() * $this->share());

        if ($unallocatedCount === 0) {
            return $orders;
        }

        $unallocatedKeys = $orders
            ->shuffle()
            ->take($unallocatedCount)
            ->map(fn (SourceOrder $order) => $order->key())
            ->all();

        return $orders->map(
            fn (SourceOrder $order) => in_array($order->key(), $unallocatedKeys, true)
                ? $order->withDepartment(DepartmentMap::FALLBACK[0])
                : $order
        )->values();
    }

    /**
     * Проверочное чтение по ключам идёт мимо подмены подразделения.
     *
     * Команда orders:refresh служит ответу «что сейчас лежит в 1С и что из
     * этого приняло приложение». Если бы декоратор и здесь случайно отправлял
     * часть заказов в «Распределение», проверять стало бы нечего: невозможно
     * отличить правку в 1С от игры тестового режима.
     *
     * @param  array<int, array{0: string, 1: int}>  $keys
     * @return Collection<int, SourceOrder>
     */
    public function ordersByKeys(array $keys): Collection
    {
        return $this->source->ordersByKeys($keys);
    }

    private function share(): float
    {
        return max(0.0, min(1.0, $this->unallocatedShare));
    }
}
