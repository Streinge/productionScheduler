<?php

namespace Tests\Unit;

use App\Support\Export\SectionScheduleSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PHPUnit\Framework\TestCase;

class SectionScheduleSheetTest extends TestCase
{
    private const ROW = [
        'orderNumber' => 'И0000000348',
        'counterparty' => 'ООО «Ромашка»',
        'item' => 'Китель парадный «Кадет», тёмно-синий/красный',
        'quantity' => 12,
        'startAt' => '28.09.2026',
        'readyAt' => '01.10.2026',
        'manager' => 'Петров',
        'works' => 'Вышивка',
    ];

    public function testSheetIsLaidOutForLandscapeA4WithTheAgreedMargins(): void
    {
        $sheet = (new SectionScheduleSheet())->build('Цех ЧТЗ — Основной цех', [self::ROW])->getActiveSheet();

        $setup = $sheet->getPageSetup();
        $this->assertSame(PageSetup::PAPERSIZE_A4, $setup->getPaperSize());
        $this->assertSame(PageSetup::ORIENTATION_LANDSCAPE, $setup->getOrientation());

        // Заголовок и шапка — с первой строки, иначе PDF их не повторит.
        $this->assertSame([1, 2], $setup->getRowsToRepeatAtTop());

        $margins = $sheet->getPageMargins();
        $this->assertEqualsWithDelta(20, $margins->getLeft() * 25.4, 0.01);
        $this->assertEqualsWithDelta(20, $margins->getRight() * 25.4, 0.01);
        $this->assertEqualsWithDelta(20, $margins->getTop() * 25.4, 0.01);
        $this->assertEqualsWithDelta(20, $margins->getBottom() * 25.4, 0.01);

        // Колонки занимают ровно ширину листа между полями: 297 − 20 − 20.
        $width = 0;

        foreach (range('A', 'H') as $column) {
            $width += $sheet->getColumnDimension($column)->getWidth('mm');
        }

        // Excel хранит ширину в своих единицах (доля ширины символа), и
        // миллиметры туда-обратно теряют около миллиметра на всю таблицу.
        $this->assertEqualsWithDelta(257, $width, 1.5);
    }

    public function testCellsHoldTheRowInColumnOrder(): void
    {
        $sheet = (new SectionScheduleSheet())->build('Цех ЧТЗ — Основной цех', [self::ROW])->getActiveSheet();

        $this->assertSame('Цех ЧТЗ — Основной цех', $sheet->getCell('A1')->getValue());
        $this->assertSame('№ заказа', $sheet->getCell('A2')->getValue());
        $this->assertSame('Вышивка / логотип', $sheet->getCell('H2')->getValue());

        $this->assertSame('И0000000348', $sheet->getCell('A3')->getValue());
        $this->assertSame('ООО «Ромашка»', $sheet->getCell('B3')->getValue());
        $this->assertSame(12, $sheet->getCell('D3')->getValue());
        $this->assertSame('01.10.2026', $sheet->getCell('F3')->getValue());
        $this->assertSame('Вышивка', $sheet->getCell('H3')->getValue());
    }

    public function testEmptySectionSaysSo(): void
    {
        $sheet = (new SectionScheduleSheet())->build('Цех ЧТЗ — Основной цех', [])->getActiveSheet();

        $this->assertSame('Заказов в плане участка нет', $sheet->getCell('A3')->getValue());
    }

    public function testBothFilesAreWritten(): void
    {
        $export = new SectionScheduleSheet();

        $this->assertStringStartsWith('PK', $export->xlsx($export->build('Участок', [self::ROW])));
        $this->assertStringStartsWith('%PDF', $export->pdf($export->build('Участок', [self::ROW])));
    }
}
