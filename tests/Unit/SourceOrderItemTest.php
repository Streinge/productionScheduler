<?php

namespace Tests\Unit;

use App\Support\Import\SourceOrderItem;
use PHPUnit\Framework\TestCase;

class SourceOrderItemTest extends TestCase
{
    public function testAdditionalWorkAlwaysKeepsTheSpecificationLabel(): void
    {
        $work = $this->item(
            name: 'Нанесение логотипа',
            isService: true,
            specificationName: 'ЛД большой'
        );

        $this->assertSame('Нанесение логотипа ЛД большой', $work->storedName(fromAdditionalWorks: true));
    }

    /**
     * Услуги в 1С кладут в обе табличные части как придётся: в базе есть
     * заказы, где подпись логотипа стоит в «Продукции» («логотип
     * Автокомплект», «РУБЛЕВКА»), а строки доп. работ идут без неё.
     */
    public function testServiceInProductsKeepsTheSpecificationLabel(): void
    {
        $service = $this->item(
            name: 'Нанесение логотипа',
            isService: true,
            specificationName: 'логотип Автокомплект'
        );

        $this->assertSame(
            'Нанесение логотипа логотип Автокомплект',
            $service->storedName(fromAdditionalWorks: false)
        );
    }

    /**
     * У изделия подпись была бы мусором: спецификация дублирует название с
     * размером, а повтор строки означает то же изделие того же размера.
     */
    public function testProductKeepsItsPlainName(): void
    {
        $product = $this->item(
            name: 'Костюм "Дока-3" СТ р.48-50/170-176',
            isService: false,
            specificationName: 'Костюм "Дока-3" СТ р.48-50/170-176 (т.синий/желтый)'
        );

        $this->assertSame(
            'Костюм "Дока-3" СТ р.48-50/170-176',
            $product->storedName(fromAdditionalWorks: false)
        );
    }

    public function testSpecificationGuidIsUsedWhenTheNameIsEmpty(): void
    {
        $work = $this->item(name: 'Вышивка', isService: true, specificationGuid: 'ab12cd34');

        $this->assertSame('Вышивка ab12cd34', $work->storedName(fromAdditionalWorks: true));
    }

    public function testNameStaysPlainWithoutAnySpecification(): void
    {
        $work = $this->item(name: 'Вышивка', isService: true);

        $this->assertSame('Вышивка', $work->storedName(fromAdditionalWorks: true));
    }

    private function item(
        string $name,
        bool $isService = false,
        ?string $specificationName = null,
        ?string $specificationGuid = null
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: 12.0,
            sewingCost: null,
            isService: $isService,
            specificationName: $specificationName,
            specificationGuid: $specificationGuid
        );
    }
}
