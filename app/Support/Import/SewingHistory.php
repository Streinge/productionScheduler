<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;

/**
 * Когда артикул шили в последний раз — по истории 1С (решение пользователя
 * 2026-09-30): дата создания последнего исполненного заказа на производство с
 * этим артикулом, не считая заказа, который сейчас импортируется.
 */
interface SewingHistory
{
    public function lastExecutedAt(string $sku, string $exceptNumber, int $exceptYear): ?CarbonImmutable;

    /**
     * Самая маленькая цена пошива артикула в 1С среди его размеров — для
     * размеров заказа, у которых своей цены нет (решение пользователя
     * 2026-10-02: разница цен размеров — наценка за большой размер).
     */
    public function minSewingCost(string $sku): ?float;
}
