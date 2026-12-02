<?php

namespace Tests\Feature;

use App\Enums\SewingCostSource;
use App\Models\ProductionOrder;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ServiceSku;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderChangeDetectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
    }

    public function testTheSameOrderIsNotChanged(): void
    {
        $source = $this->makeOrder();
        $stored = $this->store($source);

        $this->assertFalse($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedQuantityIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [$this->makeItem(quantity: 20.0)]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testAddedItemIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [
            $this->makeItem(),
            $this->makeItem(name: 'Китель парадный «Кадет» р.50/170')
        ]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedSkuIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [$this->makeItem(sku: 'КУР320')]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedCharacteristicIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [$this->makeItem(characteristic: 'чёрный')]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedDesiredReadyAtIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(desiredReadyAt: '2026-11-20');

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testEmptyDesiredReadyAtIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(desiredReadyAt: null);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedCounterpartyIsNotACHange(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(counterparty: 'ООО «Василёк»');

        $this->assertFalse($this->detector()->hasChanged($source, $stored));
    }

    public function testAddedEmbroideryIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(additionalWorks: [
            $this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', quantity: 170.0, sewingCost: 2.0)
        ]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedSpecificationOfTheWorkIsFound(): void
    {
        $withMolniya = $this->makeOrder(additionalWorks: [
            $this->makeItem(name: 'Нанесение логотипа', sku: 'ЛОГ001', specificationName: 'Молния 3х4 белый')
        ]);

        $stored = $this->store($withMolniya);

        $withStar = $this->makeOrder(additionalWorks: [
            $this->makeItem(name: 'Нанесение логотипа', sku: 'ЛОГ001', specificationName: 'Звезда 5х5 красная')
        ]);

        $this->assertTrue($this->detector()->hasChanged($withStar, $stored));
    }

    public function testItemOrderDoesNotMatter(): void
    {
        $stored = $this->store($this->makeOrder(items: [
            $this->makeItem(name: 'Китель парадный «Кадет» р.44/164'),
            $this->makeItem(name: 'Китель парадный «Кадет» р.50/170')
        ]));

        $swapped = $this->makeOrder(items: [
            $this->makeItem(name: 'Китель парадный «Кадет» р.50/170'),
            $this->makeItem(name: 'Китель парадный «Кадет» р.44/164')
        ]);

        $this->assertFalse($this->detector()->hasChanged($swapped, $stored));
    }

    /**
     * Заказ на разборе хранится без позиций, и раньше это делало его
     * «изменившимся» в каждом прогоне импорта: пустой состав никогда не
     * совпадал с непустым источником. Сравнение идёт по причинам разбора.
     */
    public function testUntouchedOrderUnderReviewIsNotChanged(): void
    {
        $source = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: null, sewingCost: null)
        ]);

        $stored = $this->store($source);

        $this->assertSame(0, $stored->items()->count());
        $this->assertTrue($stored->manualReviews()->exists());
        $this->assertFalse($this->detector()->hasChanged($source, $stored));
    }

    public function testOrderUnderReviewDiffersFromOrderWithItems(): void
    {
        $stored = $this->store($this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: null, sewingCost: null)
        ]));

        $fixed = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: 'УСЛ001', sewingCost: 150.0)
        ]);

        $this->assertSame(0, $stored->items()->count());
        $this->assertTrue($this->detector()->hasChanged($fixed, $stored));
    }

    private function detector(): OrderChangeDetector
    {
        return app(OrderChangeDetector::class);
    }

    public function testChangedSewingCostIsFound(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [$this->makeItem(sewingCost: 693.0)]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testTheSameSewingCostIsNotChange(): void
    {
        $stored = $this->store($this->makeOrder());

        $source = $this->makeOrder(items: [$this->makeItem(sewingCost: 630.0)]);

        $this->assertFalse($this->detector()->hasChanged($source, $stored));
    }

    public function testChangedSewingCostOfAdditionalWorkIsFound(): void
    {
        // Артикул обязателен: без него заказ уходит на разбор и хранится без
        // позиций, а тогда сравниваются причины разбора, а не цены.
        $work = $this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', quantity: 15.0, sewingCost: 2.0);
        $stored = $this->store($this->makeOrder(additionalWorks: [$work]));

        $source = $this->makeOrder(additionalWorks: [
            $this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', quantity: 15.0, sewingCost: 2.5)
        ]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testAppearedSewingCostIsFound(): void
    {
        $stored = $this->store($this->makeOrder(items: [$this->makeItem(sewingCost: null)]));

        $source = $this->makeOrder(items: [$this->makeItem(sewingCost: 630.0)]);

        $this->assertTrue($this->detector()->hasChanged($source, $stored));
    }

    public function testOurServiceSkuAndHeadCostAreNotAChange(): void
    {
        $service = new SourceOrderItem(
            nomenclatureName: 'Услуги по пошиву',
            sku: null,
            characteristicName: null,
            quantity: 1.0,
            sewingCost: null,
            isService: true
        );
        $source = $this->makeOrder(items: [$service]);
        $stored = $this->store($source);

        app(ServiceSku::class)->priced(
            $stored->items->first()->product,
            450.0,
            SewingCostSource::HeadProduction,
            null
        );

        $this->assertFalse($this->detector()->hasChanged($source, $stored->fresh()->load(
            'items.product.nomenclature',
            'items.product.actualSewingCost',
            'additionalWorks.product.nomenclature',
            'additionalWorks.product.actualSewingCost'
        )));
    }

    private function store(SourceOrder $source): ProductionOrder
    {
        $stored = app(ProductionOrderImporter::class)->importNew($source);

        return $stored->load(
            'items.product.nomenclature',
            'items.product.actualSewingCost',
            'additionalWorks.product.nomenclature',
            'additionalWorks.product.actualSewingCost'
        );
    }

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $additionalWorks
     */
    private function makeOrder(
        array $items = [],
        array $additionalWorks = [],
        ?string $desiredReadyAt = '2026-10-15',
        string $counterparty = 'ООО «Ромашка»'
    ): SourceOrder {
        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Резерв',
            counterparty: $counterparty,
            desiredReadyAt: $desiredReadyAt === null ? null : CarbonImmutable::parse($desiredReadyAt),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: $items === [] ? [$this->makeItem()] : $items,
            additionalWorks: $additionalWorks
        );
    }

    private function makeItem(
        string $name = 'Китель парадный «Кадет» р.44/164',
        ?string $sku = 'КУР319',
        float $quantity = 12.0,
        ?float $sewingCost = 630.0,
        string $characteristic = 'тёмно-синий/красный',
        ?string $specificationName = null
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: $sku,
            characteristicName: $characteristic,
            quantity: $quantity,
            sewingCost: $sewingCost,
            specificationName: $specificationName
        );
    }
}
