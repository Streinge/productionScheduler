<?php

namespace App\Support\Export;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\IWriter;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Лист выгрузки плана участка — один на XLSX и PDF (решение пользователя
 * 2026-09-27: только PhpSpreadsheet, PDF через её выгрузку с движком mPDF,
 * своих HTML-шаблонов не писать). Колонки, шрифт и поля задаются здесь один
 * раз, поэтому оба файла выглядят одинаково.
 *
 * Лист А4, альбомный, поля по 20 мм со всех сторон (решение пользователя
 * 2026-09-27) — значит, на таблицу 257 мм. Ширины колонок в сумме дают ровно
 * столько.
 *
 * Шрифт — Arial: он есть в любом Excel. mPDF Arial не знает и подставляет свой
 * DejaVu Sans Condensed — в нём есть кириллица, и он уже Arial, так что
 * уместившееся в XLSX в PDF умещается тем более.
 */
final class SectionScheduleSheet
{
    private const FONT = 'Arial';

    private const FONT_SIZE = 9;

    private const TITLE_FONT_SIZE = 12;

    /** Поля страницы со всех сторон, мм. */
    private const MARGIN = 20;

    /**
     * Колонки: ключ строки из `SectionScheduleRows`, заголовок, ширина в мм,
     * выравнивание. Сумма ширин — 257 мм, ширина листа между полями.
     */
    private const COLUMNS = [
        ['orderNumber', '№ заказа', 24, Alignment::HORIZONTAL_LEFT],
        ['counterparty', 'Контрагент', 45, Alignment::HORIZONTAL_LEFT],
        ['item', 'Изделие', 66, Alignment::HORIZONTAL_LEFT],
        ['quantity', 'Кол-во', 14, Alignment::HORIZONTAL_RIGHT],
        ['startAt', 'Начало', 20, Alignment::HORIZONTAL_CENTER],
        ['readyAt', 'Отгрузка', 20, Alignment::HORIZONTAL_CENTER],
        ['manager', 'Менеджер', 37, Alignment::HORIZONTAL_LEFT],
        ['works', 'Вышивка / логотип', 31, Alignment::HORIZONTAL_LEFT],
    ];

    /** Строка заголовка таблицы: первая — название участка и дата плана. */
    private const HEADER_ROW = 2;

    /**
     * @param  array<int, array<string, string|int>>  $rows  строки из SectionScheduleRows
     */
    public function build(string $title, array $rows): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setTitle($title);
        $spreadsheet->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(self::FONT_SIZE);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('План');

        $this->page($sheet);
        $this->title($sheet, $title);
        $this->header($sheet);
        $this->body($sheet, $rows);

        return $spreadsheet;
    }

    public function xlsx(Spreadsheet $spreadsheet): string
    {
        return $this->write(new Xlsx($spreadsheet));
    }

    public function pdf(Spreadsheet $spreadsheet): string
    {
        return $this->write(new Mpdf($spreadsheet));
    }

    private function page(Worksheet $sheet): void
    {
        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            // Excel при печати ужимает таблицу по ширине в одну страницу, если
            // шрифт у кого-то другой и колонки чуть не влезли.
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            // Заголовок и шапка таблицы повторяются на каждой странице. С первой
            // строки, а не только шапку: PDF-выгрузка PhpSpreadsheet повторяет
            // строки, только если они начинаются с первой строки листа, иначе
            // молча не повторяет ничего.
            ->setRowsToRepeatAtTopByStartAndEnd(1, self::HEADER_ROW);

        // PhpSpreadsheet хранит поля в дюймах.
        $sheet->getPageMargins()
            ->setLeft(self::MARGIN / 25.4)
            ->setRight(self::MARGIN / 25.4)
            ->setTop(self::MARGIN / 25.4)
            ->setBottom(self::MARGIN / 25.4)
            ->setHeader(0)
            ->setFooter(0);

        foreach (self::COLUMNS as $index => [, , $width]) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width, 'mm');
        }
    }

    private function title(Worksheet $sheet, string $title): void
    {
        $last = $this->lastColumn();

        $sheet->setCellValue('A1', $title);
        $sheet->mergeCells("A1:{$last}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(self::TITLE_FONT_SIZE);
        $sheet->getRowDimension(1)->setRowHeight(22);
    }

    private function header(Worksheet $sheet): void
    {
        foreach (self::COLUMNS as $index => [, $caption]) {
            $sheet->setCellValue([$index + 1, self::HEADER_ROW], $caption);
        }

        $range = 'A' . self::HEADER_ROW . ':' . $this->lastColumn() . self::HEADER_ROW;
        $style = $sheet->getStyle($range);

        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEEEEE');
        $style->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);
        $style->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('999999');
    }

    /**
     * @param  array<int, array<string, string|int>>  $rows
     */
    private function body(Worksheet $sheet, array $rows): void
    {
        $first = self::HEADER_ROW + 1;

        foreach ($rows as $offset => $row) {
            foreach (self::COLUMNS as $index => [$key]) {
                // Номер заказа — текст, а не число: иначе Excel съест буквенный
                // префикс или ведущие нули.
                $sheet->setCellValueExplicit(
                    [$index + 1, $first + $offset],
                    $row[$key],
                    is_int($row[$key]) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING
                );
            }
        }

        if ($rows === []) {
            $sheet->setCellValue([1, $first], 'Заказов в плане участка нет');
            $sheet->mergeCells("A{$first}:" . $this->lastColumn() . $first);

            return;
        }

        $last = $first + count($rows) - 1;
        $range = "A{$first}:" . $this->lastColumn() . $last;

        $sheet->getStyle($range)->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        $sheet->getStyle($range)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BBBBBB');

        foreach (self::COLUMNS as $index => [, , , $align]) {
            $column = $this->column($index);

            // Отступ 1 — поле со стороны выравнивания (в PDF ~2,4 мм, в Excel —
            // символ): без него текст прилипает к линиям таблицы. У колонок по
            // центру он не нужен и в PDF не работает.
            $sheet->getStyle("{$column}{$first}:{$column}{$last}")->getAlignment()
                ->setHorizontal($align)
                ->setIndent($align === Alignment::HORIZONTAL_CENTER ? 0 : 1);
        }
    }

    private function lastColumn(): string
    {
        return $this->column(count(self::COLUMNS) - 1);
    }

    private function column(int $index): string
    {
        return chr(ord('A') + $index);
    }

    /**
     * Писатели PhpSpreadsheet пишут в файл; для ответа браузеру нужно
     * содержимое — пишем во временный файл и сразу его удаляем.
     */
    private function write(IWriter $writer): string
    {
        $path = tempnam(sys_get_temp_dir(), 'plan');

        try {
            $writer->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}
