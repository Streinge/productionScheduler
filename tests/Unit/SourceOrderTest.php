<?php

namespace Tests\Unit;

use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SourceOrderTest extends TestCase
{
    public function testKeyIsMadeOfYearAndNumber(): void
    {
        $order = $this->makeOrder();

        $this->assertSame('2026/И0000000348', $order->key());
    }

    public function testWorkNamesTakeBothTableParts(): void
    {
        $order = $this->makeOrder(
            items: [
                $this->makeItem('Китель парадный «Кадет»'),
                $this->makeItem('Галстук Кадет')
            ],
            additionalWorks: [$this->makeItem('Вышивка', quantity: 200.0, sewingCost: 2.0), $this->makeItem('Услуги по пошиву', sewingCost: null)]
        );

        $this->assertSame(
            ['Китель парадный «Кадет»', 'Галстук Кадет', 'Вышивка', 'Услуги по пошиву'],
            $order->workNames()
        );
    }

    public function testWorkNamesAreEmptyWhenBothTablePartsAreEmpty(): void
    {
        $order = $this->makeOrder(items: [], additionalWorks: []);

        $this->assertSame([], $order->workNames());
    }

    public function testTotalSewingCostMultipliesPriceByQuantity(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem('Китель', quantity: 12.0, sewingCost: 630.0),
            $this->makeItem('Галстук', quantity: 20.0, sewingCost: 15.0)
        ]);

        $this->assertSame(7860.0, $order->totalSewingCost());
    }

    public function testTotalSewingCostIsUnknownWhenAnyItemHasNoPrice(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem('Китель', quantity: 12.0, sewingCost: 630.0),
            $this->makeItem('Услуги по пошиву', quantity: 200.0, sewingCost: null)
        ]);

        $this->assertNull($order->totalSewingCost());
    }

    public function testTotalSewingCostIsUnknownWhenOrderHasNoItems(): void
    {
        $order = $this->makeOrder(items: []);

        $this->assertNull($order->totalSewingCost());
    }

    public function testWholeQuantityIsNotFractional(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem('Китель', quantity: 12.0),
            $this->makeItem('Галстук', quantity: 200.0)
        ]);

        $this->assertFalse($order->hasFractionalQuantity());
    }

    public function testFractionalQuantityIsFoundInAnyItem(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem('Китель', quantity: 12.0),
            $this->makeItem('Галстук', quantity: 3.5)
        ]);

        $this->assertTrue($order->hasFractionalQuantity());
    }

    public function testFractionalQuantityIsFoundInAdditionalWorks(): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem('Китель', quantity: 12.0)],
            additionalWorks: [$this->makeItem('Вышивка', quantity: 170.5)]
        );

        $this->assertTrue($order->hasFractionalQuantity());
    }

    public function testOrderWithoutItemsHasNoFractionalQuantity(): void
    {
        $order = $this->makeOrder(items: []);

        $this->assertFalse($order->hasFractionalQuantity());
    }

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $additionalWorks
     */
    private function makeOrder(array $items = [], array $additionalWorks = []): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Цех Ленинский',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-09-02'),
            responsibleGuid: '9a1f0c3d5e6b4a7c8d9e0f1a2b3c4d5e',
            responsibleName: 'Петров',
            items: $items,
            additionalWorks: $additionalWorks
        );
    }

    private function makeItem(
        string $name,
        float $quantity = 1.0,
        ?float $sewingCost = 100.0
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: 'КУР319',
            characteristicName: 'тёмно-синий/красный',
            quantity: $quantity,
            sewingCost: $sewingCost
        );
    }
}
