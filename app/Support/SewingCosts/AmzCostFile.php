<?php

namespace App\Support\SewingCosts;

/**
 * Цены пошива потока спецодежды цеха АМЗ (`AmzCost.xlsx`): одна шапка —
 * «Артикул АМЗ», «Артикул наш», «Наименование», «Пошив». Строка без цены
 * пошива не берётся, без артикулов — берётся как есть: файл копируется в
 * базу строка в строку.
 */
final class AmzCostFile extends CostSheetReader
{
    private const AMZ_SKU = 'Артикул АМЗ';
    private const SKU = 'Артикул наш';
    private const NAME = 'Наименование';
    private const SEWING = 'Пошив';

    /**
     * @return array<int, array{sku: ?string, amz_sku: ?string, name: ?string, sewing_cost: float}>
     */
    public function rows(string $path): array
    {
        $rows = [];

        foreach ($this->open($path)->getWorksheetIterator() as $sheet) {
            $skuColumn = $this->column($sheet, 1, self::SKU);
            $amzSkuColumn = $this->column($sheet, 1, self::AMZ_SKU);
            $nameColumn = $this->column($sheet, 1, self::NAME);
            $sewingColumn = $this->column($sheet, 1, self::SEWING);

            if ($skuColumn === null || $amzSkuColumn === null || $sewingColumn === null) {
                continue;
            }

            $last = $sheet->getHighestRow();

            for ($row = 2; $row <= $last; $row++) {
                $cost = $this->cost($sheet, $sewingColumn, $row);

                if ($cost === null) {
                    continue;
                }

                $rows[] = [
                    'sku' => $this->text($sheet, $skuColumn, $row),
                    'amz_sku' => $this->text($sheet, $amzSkuColumn, $row),
                    'name' => $nameColumn === null ? null : $this->text($sheet, $nameColumn, $row),
                    'sewing_cost' => $cost
                ];
            }
        }

        return $rows;
    }
}
