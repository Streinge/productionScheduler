<?php

namespace App\Support\ProductSearch;

use App\Enums\NomenclatureKind;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductSewingCost;
use App\Support\ProductNameParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class LocalProductSearch
{
    public const LIMIT = 20;

    public function __construct(private readonly ProductNameParser $names) {}

    /**
     * Одна строка на артикул — так же, как в поиске по 1С.
     *
     * Номенклатура у нас заводится по элементам 1С, то есть по размерам: на
     * 20 артикулов приходится 74 номенклатуры, и без группировки один артикул
     * съедал бы весь список. Цена номенклатуры — самая свежая действующая
     * среди её продуктов (решение 2026-09-25), а из размеров артикула берётся
     * самая низкая: дороже бывают только нестандартные размеры с надбавками.
     * Название показывается без размера, выбирается конкретный продукт.
     *
     * @return Collection<int, array{nomenclatureId: int, productId: int, name: string, sku: string, sewingCost: ?float}>
     */
    public function search(ProductSearchQuery $query): Collection
    {
        if ($query->isEmpty()) {
            return new Collection();
        }

        // Сперва артикулы — ровно столько, сколько строк покажем, — потом все
        // подходящие номенклатуры этих артикулов.
        $skus = $this->matching($query)
            ->select('sku')
            ->groupBy('sku')
            ->orderByRaw('min(name)')
            ->limit(self::LIMIT)
            ->pluck('sku');

        $nomenclatures = $this->matching($query)
            ->whereIn('sku', $skus)
            ->with('products:id,nomenclature_id')
            ->orderBy('name')
            ->get();

        $costs = $this->actualCosts($nomenclatures->pluck('products')->flatten()->pluck('id')->all());

        $rows = $nomenclatures->map(fn (Nomenclature $nomenclature) => $this->row($nomenclature, $costs));

        return $skus
            ->map(fn (string $sku) => $this->cheapest($rows->where('sku', $sku)))
            ->values();
    }

    /**
     * Изделия (не услуги и не материалы), у которых есть хоть один продукт, с
     * совпадением в названии или в артикуле.
     *
     * Артикул сравнивается как введён и в верхнем регистре: `like` в SQLite
     * сворачивает регистр только у латиницы, а артикулы у нас кириллические
     * («КУР319»), хотя встречаются и со строчной буквой («М773н»).
     */
    private function matching(ProductSearchQuery $query): Builder
    {
        $name = '%' . $this->escapeLike(Nomenclature::searchForm($query->phrase)) . '%';
        $sku = '%' . $this->escapeLike($query->phrase) . '%';
        $upperSku = '%' . $this->escapeLike(mb_strtoupper($query->phrase)) . '%';

        return Nomenclature::query()
            ->where('kind', NomenclatureKind::Product)
            ->whereIn('id', Product::query()->select('nomenclature_id'))
            ->where(fn (Builder $where) => $where
                ->whereRaw("search_name like ? escape '\\'", [$name])
                ->orWhereRaw("sku like ? escape '\\'", [$sku])
                ->orWhereRaw("sku like ? escape '\\'", [$upperSku]));
    }

    /**
     * @param  Collection<int, ProductSewingCost>  $costs
     * @return array{nomenclatureId: int, productId: int, name: string, fullName: string, sku: string, sewingCost: ?float}
     */
    private function row(Nomenclature $nomenclature, Collection $costs): array
    {
        $cost = $nomenclature->products
            ->map(fn ($product) => $costs->get($product->id))
            ->filter()
            ->sort(fn (ProductSewingCost $a, ProductSewingCost $b) =>
                [$b->effective_at->format('Y-m-d'), $b->id] <=> [$a->effective_at->format('Y-m-d'), $a->id])
            ->first();

        return [
            'nomenclatureId' => $nomenclature->id,
            'productId' => $cost?->product_id ?? $nomenclature->products->min('id'),
            'name' => $this->names->getNameProductWithoutSize($nomenclature->name),
            'fullName' => $nomenclature->name,
            'sku' => $nomenclature->sku,
            'sewingCost' => $cost === null ? null : (float) $cost->sewing_cost
        ];
    }

    /**
     * Самая дешёвая номенклатура артикула среди тех, у кого цена есть; нет
     * цены ни у кого — первая по названию.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function cheapest(Collection $rows): array
    {
        $priced = $rows->filter(fn (array $row) => $row['sewingCost'] !== null);

        $row = $priced->isEmpty()
            ? $rows->sortBy('fullName')->first()
            : $priced->sortBy([['sewingCost', 'asc'], ['fullName', 'asc']])->first();

        unset($row['fullName']);

        return $row;
    }

    /**
     * @param  int[]  $productIds
     * @return Collection<int, ProductSewingCost>
     */
    private function actualCosts(array $productIds): Collection
    {
        return ProductSewingCost::query()
            ->whereIn('product_id', $productIds)
            ->where('is_actual', true)
            ->get()
            ->keyBy('product_id');
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
