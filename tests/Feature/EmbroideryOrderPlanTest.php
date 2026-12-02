<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\ProductivityOperation;
use App\Models\ProductionOrder;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Заказы вышивки считаются стежками из обеих табличных частей (решения
 * пользователя 2026-10-02, разбор апрельских заказов 2025 года).
 */
class EmbroideryOrderPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['plan.logo_section_enabled' => false]);

        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();
    }

    /** И0000000692: одна вышивка в обеих частях — считается один раз. */
    public function testRepeatedEmbroideryIsCountedOnce(): void
    {
        $line = $this->embroidery('Вышивка', 80, 'МЧС России', 3749);

        $stored = $this->import($this->order(DepartmentMap::LOGO_DEPARTMENT, [$line], [$line]));

        $this->assertSame([], $stored->manualReviews->pluck('reason')->all());
        $this->assertSame(80.0 * 3749, $stored->work_amount);

        $plan = $this->planLine();

        $this->assertSame('Участок вышивки', $plan['workshopSectionName']);
        $this->assertSame(80, $plan['item']['quantity']);
        $this->assertEquals(3749, $plan['item']['sewingCost']);
        $this->assertNull($plan['item']['sku']);
    }

    /**
     * И0000000811: шеврон со стежками, вышивка рамки и вышивка без рамки —
     * сумма трёх; шеврону без артикула выдаётся служебный.
     */
    public function testDifferentEmbroideriesAreSummed(): void
    {
        $chevron = new SourceOrderItem(
            nomenclatureName: 'Шеврон "Ароматный мир"',
            sku: null,
            characteristicName: null,
            quantity: 1500.0,
            sewingCost: 9.3,
            specificationName: 'вышивка шеврона с рамкой',
            stitches: 6540
        );

        $stored = $this->import($this->order(
            DepartmentMap::LOGO_DEPARTMENT,
            [$chevron, $this->embroidery('Вышивка', 750, 'рамка', 1897)],
            [$this->embroidery('Вышивка', 200, 'без рамки', 4643)]
        ));

        $this->assertSame([], $stored->manualReviews->pluck('reason')->all());
        $this->assertSame(1500.0 * 6540 + 750.0 * 1897 + 200.0 * 4643, $stored->work_amount);
        $this->assertSame(1500, $this->planLine()['item']['quantity']);
    }

    /**
     * Шеврон без стежков — носитель: длительность только по вышивке из доп.
     * работ.
     */
    public function testChevronWithoutStitchesIsOnlyTheCarrier(): void
    {
        $chevron = new SourceOrderItem(
            nomenclatureName: 'Шеврон ООО ЧОО «Защита»',
            sku: null,
            characteristicName: null,
            quantity: 200.0,
            sewingCost: null,
            specificationName: 'Шеврон «Защита»'
        );

        $stored = $this->import($this->order(
            DepartmentMap::LOGO_DEPARTMENT,
            [$chevron],
            [$this->embroidery('Вышивка', 200, 'Защита 11.20*5.06', 5177)]
        ));

        $this->assertSame([], $stored->manualReviews->pluck('reason')->all());
        $this->assertSame(200.0 * 5177, $stored->work_amount);
    }

    /**
     * И0000000706: в «Продукции» пошивного заказа манишка, логотип и
     * вышивка, вышивка повторена в доп. работах. Пошив — только манишка,
     * «…выш» — вышивка один раз, логотип не планируется.
     */
    public function testSewingOrderSendsProductEmbroideryToInternalOrder(): void
    {
        $embroidery = $this->embroidery('Вышивка', 10, 'Спар 90*20', 3468);
        $logo = new SourceOrderItem(
            nomenclatureName: 'Нанесение логотипа',
            sku: null,
            characteristicName: null,
            quantity: 10.0,
            sewingCost: null,
            isService: true,
            specificationName: 'логотип Мерчендайзер'
        );
        $vest = new SourceOrderItem(
            nomenclatureName: 'Манишка для мерчендайзеров',
            sku: 'ЖИЛ037',
            characteristicName: 'серый',
            quantity: 10.0,
            sewingCost: 44.0
        );

        $stored = $this->import($this->order('Цех Ленинский', [$vest, $logo, $embroidery], [$embroidery, $logo]));

        $this->assertSame([], $stored->manualReviews->pluck('reason')->all());
        $this->assertSame(['ЖИЛ037'], $stored->items->map(fn ($item) => $item->product->nomenclature->sku)->all());

        $internal = ProductionOrder::query()->where('order_number', 'И0000000706выш')->firstOrFail();

        $this->assertSame(10.0 * 3468, $internal->work_amount);
    }

    /** И0000000753: вышивка без изделия в пошивном цехе — к НПР. */
    public function testEmbroideryInSewingDepartmentWaitsForOneC(): void
    {
        $stored = $this->import($this->order('Трикотаж АМЗ', [], [
            $this->embroidery('Вышивка', 1, 'outlaw', 5064),
            $this->embroidery('Вышивка', 1, 'culture', 4624)
        ]));

        $this->assertSame(
            [ManualReviewReason::EmbroideryInSewingDepartment],
            $stored->manualReviews->pluck('reason')->all()
        );
    }

    /** Повторный импорт того же заказа вышивки изменением не считается. */
    public function testSameEmbroideryOrderIsNotChanged(): void
    {
        $chevron = new SourceOrderItem(
            nomenclatureName: 'Шеврон "Ароматный мир"',
            sku: null,
            characteristicName: null,
            quantity: 1500.0,
            sewingCost: 9.3,
            specificationName: 'вышивка шеврона с рамкой',
            stitches: 6540
        );
        $order = $this->order(
            DepartmentMap::LOGO_DEPARTMENT,
            [$chevron],
            [$this->embroidery('Вышивка', 200, 'без рамки', 4643)]
        );

        $stored = $this->import($order);

        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged($order, $stored->fresh()));
    }

    private function import(SourceOrder $order): ProductionOrder
    {
        return app(ProductionOrderImporter::class)->importNew($order)->fresh(['manualReviews', 'items.product.nomenclature']);
    }

    /**
     * @return array<string, mixed>
     */
    private function planLine(): array
    {
        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        return array_values($contents)[0];
    }

    private function embroidery(string $name, int $quantity, string $specification, int $stitches): SourceOrderItem
    {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: (float) $quantity,
            sewingCost: 2.0,
            isService: true,
            specificationName: $specification,
            stitches: $stitches
        );
    }

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $works
     */
    private function order(string $department, array $items, array $works): SourceOrder
    {
        return new SourceOrder(
            orderNumber: $department === 'Цех Ленинский' ? 'И0000000706' : 'И0000000692',
            orderYear: 2025,
            documentAt: CarbonImmutable::parse('2025-04-03 14:32:23'),
            department: $department,
            counterparty: 'ООО «ОРИОН»',
            desiredReadyAt: CarbonImmutable::parse('2025-05-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: $items,
            additionalWorks: $works
        );
    }

    private function setProductivity(): void
    {
        $departments = new DepartmentMap();
        $sewingSections = $departments->sewingSections()->keyBy('id');

        foreach ($departments->workingSections() as $section) {
            $operations = $sewingSections->has($section->id)
                ? ProductivityOperation::cases()
                : [ProductivityOperation::Sewing];

            foreach ($operations as $operation) {
                WorkshopSectionAverageProductivity::factory()
                    ->for($section)
                    ->actual()
                    ->operation($operation)
                    ->create([
                        'productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10
                    ]);
            }
        }
    }
}
