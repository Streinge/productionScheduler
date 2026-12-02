<?php

namespace App\Support\ProductSearch;

use App\Enums\NomenclatureKind;
use App\Models\Product;
use App\Models\User;
use App\Support\Exceptions\OneCProductRefusedException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

final class LocalProductPicker
{
    public function __construct(
        private readonly OneCProductCatalog $catalog,
        private readonly ProductCost $cost
    ) {}

    /**
     * @return array{nomenclatureId: int, productId: int, name: string, sku: string, sewingCost: float}
     */
    public function pick(Product $product, ?float $managerCost, User $manager): array
    {
        $nomenclature = $product->nomenclature;

        if ($nomenclature->kind !== NomenclatureKind::Product) {
            throw new OneCProductRefusedException('Для возможного заказа нужно изделие, а не услуга или материал.');
        }

        $oneCCost = $this->oneCCost($nomenclature->name, $nomenclature->sku);

        $cost = DB::transaction(fn () => $this->cost->settle($product, $oneCCost, $managerCost, $manager));

        return [
            'nomenclatureId' => $nomenclature->id,
            'productId' => $product->id,
            'name' => $nomenclature->name,
            'sku' => $nomenclature->sku,
            'sewingCost' => $cost
        ];
    }

    private function oneCCost(string $name, string $sku): ?float
    {
        try {
            return $this->catalog->byNameAndSku($name, $sku)?->sewingCost;
        } catch (QueryException|PDOException $exception) {
            Log::warning('Цена изделия не сверена с 1С', ['name' => $name, 'sku' => $sku, 'error' => $exception->getMessage()]);

            return null;
        }
    }
}
