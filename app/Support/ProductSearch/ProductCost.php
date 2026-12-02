<?php

namespace App\Support\ProductSearch;

use App\Enums\SewingCostSource;
use App\Models\Product;
use App\Models\User;
use App\Support\Exceptions\OneCProductRefusedException;

final class ProductCost
{
    public const NEEDS_COST = 'Нужна цена пошива: в 1С её нет — укажите цену за единицу.';

    public function settle(Product $product, ?float $oneCCost, ?float $managerCost, User $manager): float
    {
        if ($oneCCost !== null) {
            return $product->recordOneCSewingCost($oneCCost);
        }

        $actual = $product->actualSewingCost()->value('sewing_cost');

        if ($actual !== null) {
            return (float) $actual;
        }

        if ($managerCost === null) {
            throw new OneCProductRefusedException(self::NEEDS_COST, needsCost: true);
        }

        $product->recordSewingCost($managerCost, SewingCostSource::Manager, $manager->id);

        return $managerCost;
    }
}
