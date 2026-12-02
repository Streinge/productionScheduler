<?php

namespace App\Support\ProductSearch;

use App\Enums\NomenclatureKind;
use App\Enums\Unit;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\User;
use App\Support\Exceptions\OneCProductRefusedException;
use App\Support\ProductNameParser;
use Illuminate\Support\Facades\DB;

final class OneCProductImporter
{
    public function __construct(
        private readonly OneCProductCatalog $catalog,
        private readonly ProductCost $cost
    ) {}

    /**
     * @return array{nomenclatureId: int, productId: int, name: string, sku: string, sewingCost: float}
     */
    public function import(string $ref, ?float $managerCost, User $manager): array
    {
        $source = $this->catalog->byRef($ref);

        if ($source === null) {
            throw new OneCProductRefusedException('Изделие не найдено в 1С.');
        }

        if ($source->sku === null) {
            throw new OneCProductRefusedException('У изделия в 1С нет артикула — заведите артикул в 1С.');
        }

        return DB::transaction(function () use ($source, $managerCost, $manager) {
            $nomenclature = Nomenclature::firstOrCreate(
                ['name' => $source->name, 'sku' => $source->sku],
                ['kind' => NomenclatureKind::Product, 'unit' => Unit::Piece]
            );

            $product = Product::firstOrCreate([
                'nomenclature_id' => $nomenclature->id,
                'product_characteristic_name' => ProductNameParser::DEFAULT_CHARACTERISTIC
            ]);

            $cost = $this->cost->settle($product, $source->sewingCost, $managerCost, $manager);

            return [
                'nomenclatureId' => $nomenclature->id,
                'productId' => $product->id,
                'name' => $nomenclature->name,
                'sku' => $nomenclature->sku,
                'sewingCost' => $cost
            ];
        });
    }
}
