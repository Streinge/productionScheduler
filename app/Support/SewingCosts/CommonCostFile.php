<?php

namespace App\Support\SewingCosts;

/**
 * Файл калькуляций изделий (`CostCalculations…xlsx`).
 *
 * На каждом листе изделия: первая строка шапки — «Наименование», «Арт.»,
 * вторая — «раскрой», «пошив». Строка изделия — та, где заполнен артикул;
 * ниже идут материалы без артикула. Лист без этих заголовков («СТОИМОСТЬ
 * РАБОТЫ» — расценки операций) пропускается. Строка без цены пошива не
 * берётся: по решению пользователя это то же, что «не найден».
 */
final class CommonCostFile extends CostSheetReader
{
    private const NAME = 'Наименование';
    private const SKU = 'Арт.';
    private const SEWING = 'пошив';

    /**
     * @return array<int, array{sku: string, name: ?string, sewing_cost: float}>
     */
    public function rows(string $path): array
    {
        $rows = [];

        foreach ($this->open($path)->getWorksheetIterator() as $sheet) {
            $skuColumn = $this->column($sheet, 1, self::SKU);
            $nameColumn = $this->column($sheet, 1, self::NAME);
            $sewingColumn = $this->column($sheet, 2, self::SEWING);

            if ($skuColumn === null || $sewingColumn === null) {
                continue;
            }

            $last = $sheet->getHighestRow();

            for ($row = 3; $row <= $last; $row++) {
                $sku = $this->text($sheet, $skuColumn, $row);
                $cost = $this->cost($sheet, $sewingColumn, $row);

                if ($sku === null || $cost === null) {
                    continue;
                }

                $rows[] = [
                    'sku' => $sku,
                    'name' => $nameColumn === null ? null : $this->text($sheet, $nameColumn, $row),
                    'sewing_cost' => $cost
                ];
            }
        }

        return $rows;
    }
}
