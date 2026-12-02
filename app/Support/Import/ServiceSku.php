<?php

namespace App\Support\Import;

use App\Enums\NomenclatureKind;
use App\Enums\SewingCostSource;
use App\Enums\Unit;
use App\Models\Nomenclature;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Свой артикул для услуги, у которой его нет в 1С.
 *
 * Правило пользователя (2026-09-21, уточнено 2026-09-29): артикул случайный и
 * уникальный; та же услуга (название) с той же стоимостью — тот же артикул.
 * Пока стоимость неизвестна, услуга живёт под «неоценённым» артикулом — одним
 * на название, чтобы перечитывание заказа из 1С не плодило новые.
 */
final class ServiceSku
{
    public const PREFIX = 'УСЛ-';

    /**
     * @param  float|null  $cost  стоимость за единицу; null — ещё неизвестна
     */
    public function productFor(string $name, string $characteristic, ?float $cost): Product
    {
        $found = $this->services($name, $characteristic)
            ->when(
                $cost === null,
                fn (Builder $query) => $query->whereDoesntHave('actualSewingCost'),
                fn (Builder $query) => $query->whereHas(
                    'actualSewingCost',
                    fn (Builder $costs) => $costs->where('sewing_cost', $cost)
                )
            )
            ->first();

        return $found ?? $this->create($name, $characteristic);
    }

    private function create(string $name, string $characteristic): Product
    {
        $nomenclature = Nomenclature::create([
            'name' => $name,
            'sku' => $this->uniqueSku(),
            'kind' => NomenclatureKind::Service,
            'unit' => Unit::Piece
        ]);

        return Product::create([
            'nomenclature_id' => $nomenclature->id,
            'product_characteristic_name' => $characteristic
        ]);
    }

    /**
     * Услуге заказа назначена стоимость. Уже стоит столько — она и остаётся;
     * есть та же услуга с этой стоимостью — возвращается она; услуга ещё не
     * оценена — стоимость ложится на неё; оценена иначе — новый артикул.
     */
    public function priced(Product $current, float $cost, SewingCostSource $source, ?int $enteredById): Product
    {
        $current->loadMissing('nomenclature', 'actualSewingCost');

        if ($current->actualSewingCost?->sewing_cost === $cost) {
            return $current;
        }

        $existing = $this->services($current->nomenclature->name, $current->product_characteristic_name)
            ->whereKeyNot($current->id)
            ->whereHas('actualSewingCost', fn (Builder $query) => $query->where('sewing_cost', $cost))
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $target = $current->actualSewingCost === null
            ? $current
            : $this->create($current->nomenclature->name, $current->product_characteristic_name);

        $target->recordSewingCost($cost, $source, $enteredById);

        return $target;
    }

    public function isOurs(Product $product): bool
    {
        $product->loadMissing('nomenclature');

        return $product->nomenclature->kind === NomenclatureKind::Service
            && str_starts_with($product->nomenclature->sku, self::PREFIX);
    }

    /**
     * @return Builder<Product>
     */
    private function services(string $name, string $characteristic): Builder
    {
        return Product::query()
            ->where('product_characteristic_name', $characteristic)
            ->whereHas('nomenclature', fn (Builder $query) => $query
                ->where('name', $name)
                ->where('kind', NomenclatureKind::Service)
                ->where('sku', 'like', self::PREFIX . '%'))
            ->orderBy('id');
    }

    private function uniqueSku(): string
    {
        do {
            $sku = self::PREFIX . random_int(100000, 999999);
        } while (Nomenclature::where('sku', $sku)->exists());

        return $sku;
    }
}
