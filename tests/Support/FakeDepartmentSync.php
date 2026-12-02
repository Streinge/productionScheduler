<?php

namespace Tests\Support;

use App\Models\ProductionOrder;
use App\Support\OneC\DepartmentSync;
use Illuminate\Support\Collection;

/**
 * Подменная запись в 1С: принимает всё и запоминает, что просили записать.
 *
 * Стоит в каждом тесте по умолчанию (`Tests\TestCase`): сохранение плана
 * всегда пишет в 1С, и без подмены тесты ходили бы в настоящую базу.
 */
class FakeDepartmentSync implements DepartmentSync
{
    /** @var array<int, array{0: string, 1: int}>  «номер, id нового участка» по вызовам */
    public array $written = [];

    /** @var string[]  что ответить вместо «принято» */
    public array $refusals = [];

    public function write(Collection $orders): array
    {
        foreach ($orders as $order) {
            /** @var ProductionOrder $order */
            $this->written[] = [$order->order_number, (int) $order->workshop_section_id];
        }

        return $this->refusals;
    }
}
