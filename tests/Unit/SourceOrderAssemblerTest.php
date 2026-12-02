<?php

namespace Tests\Unit;

use App\Support\Import\OneC\OneCValue;
use App\Support\Import\OneC\SourceOrderAssembler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SourceOrderAssemblerTest extends TestCase
{
    private const FIRST_REF = '9a1f0c3d5e6b4a7c8d9e0f1a2b3c4d5e';

    private const SECOND_REF = '1b2c3d4e5f60718293a4b5c6d7e8f900';

    public function testHeaderBecomesSourceOrder(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [],
            []
        );

        $order = $orders->first();

        $this->assertCount(1, $orders);
        $this->assertSame('И0000000348', $order->orderNumber);
        $this->assertSame(2026, $order->orderYear);
        $this->assertSame('2026-03-02 10:15:00', $order->documentAt->format('Y-m-d H:i:s'));
        $this->assertSame('Цех Ленинский', $order->department);
        $this->assertSame('ООО «Ромашка»', $order->counterparty);
        $this->assertSame('2026-10-15', $order->desiredReadyAt->format('Y-m-d'));
        $this->assertSame('2026-03-03', $order->approvedBySalesHeadAt->format('Y-m-d'));
        $this->assertSame(self::FIRST_REF, $order->responsibleGuid);
        $this->assertSame('Петров', $order->responsibleName);
        $this->assertTrue($order->approvedBySalesHead);
    }

    public function testSalesApprovalFlagIsIndependentOfApprovalDate(): void
    {
        $unapproved = $this->header();
        $unapproved->approved_by_sales_head = "\x00";
        $approved = $this->header(ref: self::SECOND_REF);
        $approved->approved_by_sales_head_at = '2001-01-01 00:00:00.000';
        $orders = (new SourceOrderAssembler())->assemble([$unapproved, $approved], [], []);

        $this->assertFalse($orders->first()->approvedBySalesHead);
        $this->assertNotNull($orders->first()->approvedBySalesHeadAt);
        $this->assertTrue($orders->last()->approvedBySalesHead);
        $this->assertNull($orders->last()->approvedBySalesHeadAt);
        $this->assertFalse($orders->first()->withDepartment('Цех ЧТЗ')->approvedBySalesHead);
        $this->assertFalse($orders->first()->withPricing([], [], [])->approvedBySalesHead);
    }

    public function testSampleFlagIsReadAndPreservedWithoutInventingRawProducts(): void
    {
        $header = $this->header();
        $header->is_sample = "\x01";
        $sample = (new SourceOrderAssembler())->assemble([$header], [], [])->first();
        $regular = (new SourceOrderAssembler())->assemble([$this->header()], [], [])->first();

        $this->assertTrue($sample->isSample);
        $this->assertTrue($sample->isEmptySample());
        $this->assertSame([], $sample->items);
        $this->assertTrue($sample->withDepartment('Цех ЧТЗ')->isSample);
        $this->assertTrue($sample->withPricing([], [], [])->isSample);
        $this->assertFalse($regular->isSample);
    }

    public function testItemsAndWorksGoToTheirOwnOrders(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [
                $this->header(ref: self::FIRST_REF, number: 'И0000000348'),
                $this->header(ref: self::SECOND_REF, number: 'И0000000349')
            ],
            [
                $this->item(ref: self::FIRST_REF, name: 'Китель парадный «Кадет»'),
                $this->item(ref: self::SECOND_REF, name: 'Шапка флисовая'),
                $this->item(ref: self::SECOND_REF, name: 'Галстук Кадет')
            ],
            [
                $this->work(ref: self::SECOND_REF, name: 'Вышивка')
            ]
        );

        [$first, $second] = [$orders->first(), $orders->last()];

        $this->assertSame(['Китель парадный «Кадет»'], $first->workNames());
        $this->assertSame(['Шапка флисовая', 'Галстук Кадет', 'Вышивка'], $second->workNames());
        $this->assertSame([], $first->additionalWorks);
        $this->assertSame(170.0, $second->additionalWorks[0]->quantity);
        $this->assertSame(2.0, $second->additionalWorks[0]->sewingCost);
    }

    public function testSpecificationIsReadWithNameAndFallsBackToItsId(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [
                $this->item(name: 'Нанесение логотипа', specificationName: 'Молния 3х4 белый', specificationRef: self::SECOND_REF),
                $this->item(name: 'Нанесение логотипа', specificationRef: self::FIRST_REF),
                $this->item(name: 'Китель парадный «Кадет»')
            ],
            []
        );

        [$named, $unnamed, $without] = $orders->first()->items;

        $this->assertSame('Молния 3х4 белый', $named->specificationLabel());
        $this->assertSame(self::FIRST_REF, $unnamed->specificationLabel());
        $this->assertNull($without->specificationLabel());
    }

    public function testOrderWithoutTablePartsHasNoWorkNames(): void
    {
        $orders = (new SourceOrderAssembler())->assemble([$this->header()], [], []);

        $this->assertSame([], $orders->first()->workNames());
    }

    public function testItemIsReadWithPriceAndQuantity(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [$this->item(quantity: '12.000', sewingCost: '630.00')],
            []
        );

        $item = $orders->first()->items[0];

        $this->assertSame('КУР319', $item->sku);
        $this->assertSame('тёмно-синий/красный', $item->characteristicName);
        $this->assertSame(12.0, $item->quantity);
        $this->assertSame(630.0, $item->sewingCost);
        $this->assertSame(7560.0, $orders->first()->totalSewingCost());
    }

    public function testServiceWithoutSkuAndPriceLeavesOrderUncounted(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [
                $this->item(name: 'Китель парадный «Кадет»', quantity: '12.000', sewingCost: '630.00'),
                $this->item(name: 'Услуги по пошиву', sku: '', characteristic: '', quantity: '200.000', sewingCost: '0.00')
            ],
            []
        );

        $service = $orders->first()->items[1];

        $this->assertNull($service->sku);
        $this->assertNull($service->characteristicName);
        $this->assertNull($service->sewingCost);
        $this->assertNull($orders->first()->totalSewingCost());
    }

    public function testEmptyReferencesAndDatesBecomeNull(): void
    {
        $header = $this->header();
        $header->desired_ready_at = '2001-01-01 00:00:00.000';
        $header->responsible_ref = hex2bin(OneCValue::EMPTY_GUID);
        $header->responsible_name = null;

        $orders = (new SourceOrderAssembler())->assemble([$header], [], []);

        $this->assertNull($orders->first()->desiredReadyAt);
        $this->assertNull($orders->first()->responsibleGuid);
        $this->assertNull($orders->first()->responsibleName);
    }

    public function testOrderWithoutDocumentDateIsRejected(): void
    {
        $header = $this->header();
        $header->document_at = '2001-01-01 00:00:00.000';

        $this->expectException(RuntimeException::class);

        (new SourceOrderAssembler())->assemble([$header], [], []);
    }

    private function header(
        string $ref = self::FIRST_REF,
        string $number = 'И0000000348',
        string $isExecuted = "\x00"
    ): object {
        return (object) [
            'document_ref' => hex2bin($ref),
            'order_number' => $number . '  ',
            'document_at' => '4026-03-02 10:15:00.000',
            'desired_ready_at' => '4026-10-15 00:00:00.000',
            'approved_by_sales_head_at' => '4026-03-03 00:00:00.000',
            'responsible_ref' => hex2bin(self::FIRST_REF),
            'department' => 'Цех Ленинский',
            'counterparty' => 'ООО «Ромашка»',
            'responsible_name' => 'Петров',
            'is_executed' => $isExecuted,
            'approved_by_sales_head' => "\x01",
            'is_sample' => "\x00"
        ];
    }

    #[DataProvider('provideStitches')]
    public function testStitchesAreReadFromTheSpecification(?string $raw, ?int $expected): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [],
            [$this->item(name: 'Вышивка', stitches: $raw)]
        );

        $this->assertSame($expected, $orders->first()->additionalWorks[0]->stitches);
    }

    public static function provideStitches(): array
    {
        return [
            'со словом' => ['стежков 3589', 3589],
            'просто число' => ['2633', 2633],
            'пробел внутри числа' => ['стежков 13 901', 13901],
            'лишние пробелы и перенос' => ["  стежков\n 4000 ", 4000],
            'два числа — не угадываем' => ['скорость 800, стежков 3589', null],
            'пусто' => ['', null],
            'нет реквизита' => [null, null],
            'без числа' => ['много', null],
            'ноль' => ['0', null],
        ];
    }

    public function testExecutedFlagIsRead(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [
                $this->header(ref: self::FIRST_REF, number: 'И0000000348'),
                $this->header(ref: self::SECOND_REF, number: 'И0000000349', isExecuted: "\x01")
            ],
            [],
            []
        );

        $this->assertFalse($orders->first()->isExecuted);
        $this->assertTrue($orders->last()->isExecuted);
    }

    public function testServiceFlagComesFromNomenclature(): void
    {
        $orders = (new SourceOrderAssembler())->assemble(
            [$this->header()],
            [$this->item(name: 'Китель парадный «Кадет»', isService: "\x00")],
            [$this->work(name: 'Нанесение логотипа')]
        );

        $order = $orders->first();

        $this->assertFalse($order->items[0]->isService);
        $this->assertTrue($order->additionalWorks[0]->isService);
    }

    private function item(
        string $ref = self::FIRST_REF,
        string $name = 'Китель парадный «Кадет»',
        string $sku = 'КУР319',
        string $characteristic = 'тёмно-синий/красный',
        string $quantity = '1.000',
        string $sewingCost = '100.00',
        string $isService = "\x00",
        string $specificationName = '',
        ?string $specificationRef = null,
        ?string $stitches = null
    ): object {
        return (object) [
            'document_ref' => hex2bin($ref),
            'nomenclature_name' => $name,
            'sku' => $sku,
            'sewing_cost' => $sewingCost,
            'is_service' => $isService,
            'characteristic_name' => $characteristic,
            'quantity' => $quantity,
            'specification_name' => $specificationName,
            'specification_ref' => $specificationRef === null
                ? hex2bin(OneCValue::EMPTY_GUID)
                : hex2bin($specificationRef),
            'specification_stitches' => $stitches
        ];
    }

    private function work(string $ref = self::FIRST_REF, string $name = 'Вышивка'): object
    {
        return $this->item(
            ref: $ref,
            name: $name,
            sku: '',
            characteristic: '',
            quantity: '170.000',
            sewingCost: '2.00',
            isService: "\x01"
        );
    }
}
