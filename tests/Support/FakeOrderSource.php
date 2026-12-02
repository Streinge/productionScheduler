<?php

namespace Tests\Support;

use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Подменный источник заказов 1С для тестов.
 *
 * Свой файл, а не класс внизу чужого теста: PSR-4 ищет класс по имени файла,
 * и объявленный вторым в `ImportOrdersTest.php` он находился только в полном
 * прогоне — при запуске одного файла тесты падали с «Class not found»
 * (вопрос 254).
 */
class FakeOrderSource implements ProductionOrderSource
{
    public ?CarbonImmutable $from = null;

    public ?CarbonImmutable $to = null;

    public Collection $orders;

    /** @var array<int, array{0: string, 1: int}> */
    public array $keys = [];

    public function __construct()
    {
        $this->orders = new Collection();
    }

    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $this->from = $from;
        $this->to = $to;

        return $this->orders;
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $keys
     */
    public function ordersByKeys(array $keys): Collection
    {
        $this->keys = $keys;

        return $this->orders->filter(
            fn (SourceOrder $order) => in_array([$order->orderNumber, $order->orderYear], $keys, true)
        )->values();
    }
}
