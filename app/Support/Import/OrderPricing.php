<?php

namespace App\Support\Import;

use App\Enums\SewingCostSource;
use App\Models\Nomenclature;
use App\Models\TrueSewingCostAmz;
use App\Models\TrueSewingCostCommon;
use App\Support\DepartmentMap;
use App\Support\SewingCosts\TrueSewingCosts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Цена пошива пошивного заказа по файлам цен (решения пользователя 2026-10-02).
 *
 * По каждому артикулу «Продукции»:
 *
 * - у размера нет цены в 1С — берётся самая маленькая цена артикула в 1С;
 * - в 1С цены нет вовсе или артикул давно не шили — общий файл цен: одна
 *   строка — её цена (давно не шили — большая из неё и цены 1С); ни одной или
 *   несколько — заказ к НПР с выпиской вариантов;
 * - заказ ложится на поток спецодежды АМЗ — ещё и файл АМЗ: одна строка —
 *   цена АМЗ, несколько — к НПР, ни одной — на потоке действует общая.
 *
 * Сырая цена 1С у позиции не затирается — см. `SourceOrderItem::comparedCost()`.
 */
final class OrderPricing
{
    public const COMMON = 'common';
    public const AMZ = 'amz';

    public const TABLE_LABELS = [
        self::COMMON => 'общий файл',
        self::AMZ => 'файл АМЗ'
    ];

    public function __construct(
        private readonly SewingHistory $history,
        private readonly TrueSewingCosts $files,
        private readonly DepartmentMap $departments
    ) {}

    public function price(SourceOrder $order): SourceOrder
    {
        if ($order->department === DepartmentMap::LOGO_DEPARTMENT) {
            return $order;
        }

        $groups = [];

        foreach ($order->items as $index => $item) {
            $sku = trim($item->sku ?? '');

            if (! $item->isService && $sku !== '') {
                $groups[$sku][] = $index;
            }
        }

        if ($groups === []) {
            return $order;
        }

        $items = $order->items;
        $problems = [];
        $amzCosts = [];
        $amzFlow = $this->onAmzFlow($order);

        foreach ($groups as $sku => $indexes) {
            $minOneC = $this->minOneC($sku, array_map(fn (int $index) => $order->items[$index], $indexes));
            $fileCost = null;

            if ($minOneC === null || $this->outdated($sku, $order)) {
                $rows = $this->files->common($sku);

                if ($rows->count() === 1) {
                    $fileCost = $rows->first()->sewing_cost;
                } else {
                    $problems[] = $this->problem($sku, self::COMMON, $rows);
                }
            }

            foreach ($indexes as $index) {
                $item = $items[$index];
                $base = $item->sewingCost ?? $minOneC;

                if ($fileCost !== null && ($base === null || $fileCost > $base)) {
                    $items[$index] = $item->withResolvedCost($fileCost, SewingCostSource::File);
                } elseif ($item->sewingCost === null && $base !== null) {
                    $items[$index] = $item->withResolvedCost($base, SewingCostSource::OneC);
                }
            }

            if ($amzFlow) {
                $rows = $this->files->amz($sku);

                if ($rows->count() === 1) {
                    $amzCosts[$sku] = $rows->first()->sewing_cost;
                } elseif ($rows->count() > 1) {
                    $problems[] = $this->problem($sku, self::AMZ, $rows);
                }
            }
        }

        return $order->withPricing(array_values($items), $problems, $amzCosts);
    }

    /**
     * Подробности причины разбора обратно в «какой файл → какой артикул».
     *
     * @return array<int, array{table: string, sku: string}>
     */
    public static function parse(?string $details): array
    {
        $found = [];
        $tables = implode('|', array_map(fn (string $label) => preg_quote($label, '/'), self::TABLE_LABELS));

        foreach (explode("\n", $details ?? '') as $line) {
            if (preg_match('/^(?<sku>.+?) \((?<label>' . $tables . ')\):/u', $line, $match) === 1) {
                $found[] = [
                    'table' => array_search($match['label'], self::TABLE_LABELS, true),
                    'sku' => $match['sku']
                ];
            }
        }

        return $found;
    }

    /**
     * @param  SourceOrderItem[]  $items  размеры одного артикула
     */
    private function minOneC(string $sku, array $items): ?float
    {
        $prices = array_values(array_filter(
            array_map(fn (SourceOrderItem $item) => $item->sewingCost, $items),
            fn (?float $price) => $price !== null
        ));

        $inOrder = $prices === [] ? null : min($prices);

        if (count($prices) === count($items)) {
            return $inOrder;
        }

        return $this->history->minSewingCost($sku) ?? $inOrder;
    }

    /**
     * Давно не шили (правило 2026-09-30): артикула у нас ещё нет, а последний
     * исполненный заказ с ним в 1С — раньше даты из настройки.
     */
    private function outdated(string $sku, SourceOrder $order): bool
    {
        if (Nomenclature::where('sku', $sku)->exists()) {
            return false;
        }

        $last = $this->history->lastExecutedAt($sku, $order->orderNumber, $order->orderYear);
        $since = CarbonImmutable::parse(config('import.sewing_cost_check_since'))->startOfDay();

        return $last !== null && $last->lt($since);
    }

    private function onAmzFlow(SourceOrder $order): bool
    {
        $section = $this->departments->resolve($order->department, $order->workNames());

        return $section !== null && $section->is($this->departments->sectionOf(DepartmentMap::AMZ_FLOW_TARGET));
    }

    /**
     * @param  Collection<int, TrueSewingCostCommon|TrueSewingCostAmz>  $rows
     * @return array{sku: string, table: string, line: string}
     */
    private function problem(string $sku, string $table, Collection $rows): array
    {
        $variants = $rows->isEmpty()
            ? 'не найден'
            : $rows->map(fn (TrueSewingCostCommon|TrueSewingCostAmz $row) => self::variant($row))->implode('; ');

        return [
            'sku' => $sku,
            'table' => $table,
            'line' => $sku . ' (' . self::TABLE_LABELS[$table] . '): ' . $variants
        ];
    }

    public static function variant(TrueSewingCostCommon|TrueSewingCostAmz $row): string
    {
        $sku = $row instanceof TrueSewingCostAmz
            ? implode(' / ', array_filter([$row->sku, $row->amz_sku]))
            : $row->sku;
        $name = $row->name === null ? '' : ' «' . $row->name . '»';

        return $sku . $name . ' — ' . rtrim(rtrim(number_format($row->sewing_cost, 2, ',', ''), '0'), ',');
    }
}
