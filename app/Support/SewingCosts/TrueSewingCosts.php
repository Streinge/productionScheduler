<?php

namespace App\Support\SewingCosts;

use App\Models\TrueSewingCostAmz;
use App\Models\TrueSewingCostCommon;
use App\Support\Import\OrderPricing;
use Illuminate\Support\Collection;

/**
 * Поиск цены пошива артикула в таблицах файлов цен — только среди
 * действующих строк.
 *
 * Ответ — все совпавшие строки: одна — цена найдена, ни одной — не найдена,
 * несколько (даже с одной ценой) — решает НПР (решение пользователя
 * 2026-10-02).
 */
final class TrueSewingCosts
{
    /**
     * @return Collection<int, TrueSewingCostCommon>
     */
    public function common(string $sku): Collection
    {
        return TrueSewingCostCommon::query()
            ->where('is_actual', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (TrueSewingCostCommon $row) => SkuMatch::matches($sku, $row->sku))
            ->values();
    }

    /**
     * Файл АМЗ: сперва «Артикул наш», потом «Артикул АМЗ» (решение
     * пользователя 2026-10-02). Не нашлось — пусто: на потоке АМЗ тогда
     * действует общая цена.
     *
     * @return Collection<int, TrueSewingCostAmz>
     */
    public function amz(string $sku): Collection
    {
        $rows = TrueSewingCostAmz::query()->where('is_actual', true)->orderBy('id')->get();

        foreach (['sku', 'amz_sku'] as $column) {
            $found = $rows->filter(fn (TrueSewingCostAmz $row) => SkuMatch::matches($sku, $row->{$column}))->values();

            if ($found->isNotEmpty()) {
                return $found;
            }
        }

        return new Collection();
    }

    /**
     * Цена, которую задал НПР на разборе (решение пользователя 2026-10-02):
     * совпавшие строки файла перестают действовать, действует новая строка с
     * артикулом заказа — следующий поиск найдёт ровно её.
     */
    public function settle(string $table, string $sku, float $cost): void
    {
        $matched = $table === OrderPricing::AMZ ? $this->amz($sku) : $this->common($sku);
        $model = $table === OrderPricing::AMZ ? TrueSewingCostAmz::class : TrueSewingCostCommon::class;

        $matched->each(function (TrueSewingCostAmz|TrueSewingCostCommon $row) {
            $row->is_actual = false;
            $row->save();
        });

        $model::create([
            'sku' => $sku,
            'name' => $matched->first()?->name,
            'sewing_cost' => $cost,
            'is_actual' => true
        ]);
    }
}
