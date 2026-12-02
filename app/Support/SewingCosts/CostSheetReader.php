<?php

namespace App\Support\SewingCosts;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Общее для двух файлов цен: открыть книгу без картинок и оформления, найти
 * столбец по заголовку, прочитать значение ячейки.
 *
 * Номера столбцов не зашиты: на листе «ТС ДОМ ТЕКС» всё сдвинуто на один
 * вправо, а файлы правят руками.
 */
abstract class CostSheetReader
{
    protected function open(string $path): Spreadsheet
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        return $reader->load($path);
    }

    /**
     * Номер столбца (с 1), в котором в строке `$row` стоит заголовок.
     */
    protected function column(Worksheet $sheet, int $row, string $title): ?int
    {
        $last = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($column = 1; $column <= $last; $column++) {
            if ($this->text($sheet, $column, $row) === $title) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Значение ячейки; у формулы — посчитанное Excel при сохранении.
     */
    protected function value(Worksheet $sheet, int $column, int $row): mixed
    {
        $cell = $sheet->getCell([$column, $row]);

        return $cell->getDataType() === DataType::TYPE_FORMULA
            ? $cell->getOldCalculatedValue()
            : $cell->getValue();
    }

    /**
     * Текст ячейки без краёв; пусто — null. Число без дробной части пишется
     * без «.0».
     */
    protected function text(Worksheet $sheet, int $column, int $row): ?string
    {
        $value = $this->value($sheet, $column, $row);

        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Цена пошива ячейки; пусто, не число или не больше нуля — null.
     */
    protected function cost(Worksheet $sheet, int $column, int $row): ?float
    {
        $value = $this->value($sheet, $column, $row);

        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return round((float) $value, 2);
    }
}
