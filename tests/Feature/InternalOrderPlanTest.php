<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Models\ProductionOrder;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalOrderPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['plan.logo_section_enabled' => true]);

        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();
    }

    public function testInternalOrdersArePlannedByTheirWorkAmountAndParentQuantity(): void
    {
        app(ProductionOrderImporter::class)->importNew($this->sewingOrder());

        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        $parent = $this->line($contents, 'И0000000348');
        $embroidery = $this->line($contents, 'И0000000348выш');
        $logo = $this->line($contents, 'И0000000348лог');

        $this->assertSame(12, $parent['item']['quantity']);
        $this->assertEquals(630, $parent['item']['sewingCost']);

        $this->assertFalse($parent['isInternal']);
        $this->assertTrue($embroidery['isInternal']);
        $this->assertSame('workwear', $parent['orderType']);
        $this->assertSame('embroidery', $embroidery['orderType']);
        $this->assertSame('logo', $logo['orderType']);
        $this->assertSame('Участок вышивки', $embroidery['workshopSectionName']);
        $this->assertSame(12, $embroidery['item']['quantity']);
        $this->assertEquals(3589, $embroidery['item']['sewingCost']);

        $this->assertSame('Участок нанесения логотипов', $logo['workshopSectionName']);
        $this->assertSame(12, $logo['item']['quantity']);
        $this->assertEquals(50, $logo['item']['sewingCost']);

        $this->assertGreaterThan($logo['sewingEndAt'], $embroidery['sewingEndAt']);
    }

    /**
     * @param  array<string, array<string, mixed>>  $contents
     * @return array<string, mixed>
     */
    private function line(array $contents, string $number): array
    {
        foreach ($contents as $line) {
            if ($line['orderNumber'] === $number) {
                return $line;
            }
        }

        $this->fail("В плане нет заказа {$number}");
    }

    private function sewingOrder(): SourceOrder
    {
        $work = fn (string $name, string $specification, ?float $cost, ?int $stitches) => new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: 12.0,
            sewingCost: $cost,
            isService: true,
            specificationName: $specification,
            stitches: $stitches
        );

        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Цех ЧТЗ',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: [new SourceOrderItem(
                nomenclatureName: 'Костюм рабочий',
                sku: 'КОС001',
                characteristicName: 'синий',
                quantity: 12.0,
                sewingCost: 630.0
            )],
            additionalWorks: [
                $work('Вышивка', 'Герб на груди', 2.0, 3589),
                $work('Нанесение логотипа', 'на спину', 30.0, null),
                $work('Нанесение логотипа', 'на рукав', 20.0, null)
            ]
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
