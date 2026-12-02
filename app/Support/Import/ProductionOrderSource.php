<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

interface ProductionOrderSource
{
    /**
     * @return Collection<int, SourceOrder>
     */
    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection;

    /**
     * Заказы по ключам «номер + год», без учёта признака «Заказ исполнен».
     *
     * Нужен проверке после правки в 1С: человек называет номер, и отбор по
     * окну дат тут только мешает. Признак исполнения снят намеренно — заказ
     * могли закрыть в 1С, и это надо увидеть, а не получить «не найден».
     *
     * @param  array<int, array{0: string, 1: int}>  $keys
     * @return Collection<int, SourceOrder>
     */
    public function ordersByKeys(array $keys): Collection;
}
