<?php

namespace Tests\Feature;

use App\Enums\SewingCostSource;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\ProductSearch\ProductCost;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Цена НПР против цены 1С — остаётся большая (решение пользователя 2026-09-30).
 */
class HigherSewingCostWinsTest extends TestCase
{
    use RefreshDatabase;

    private ProductionOrder $stored;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->stored = $this->importer()->importNew($this->order(630.0));
        $this->product = $this->stored->items()->sole()->product;
        $this->product->recordSewingCost(700.0, SewingCostSource::HeadProduction);
    }

    public function testLowerOneCPriceDoesNotReplaceTheHeadPrice(): void
    {
        $this->importer()->importChanged($this->order(650.0), $this->stored->fresh(), forcedByHead: true);

        $actual = $this->product->fresh()->actualSewingCost;
        $this->assertSame(700.0, $actual->sewing_cost);
        $this->assertSame(SewingCostSource::HeadProduction, $actual->source);
        $this->assertSame(650.0, $this->product->fresh()->latestOneCSewingCost->sewing_cost);
    }

    public function testHigherOneCPriceWins(): void
    {
        $this->importer()->importChanged($this->order(750.0), $this->stored->fresh(), forcedByHead: true);

        $actual = $this->product->fresh()->actualSewingCost;
        $this->assertSame(750.0, $actual->sewing_cost);
        $this->assertSame(SewingCostSource::OneC, $actual->source);
    }

    public function testEqualPriceKeepsTheHeadPrice(): void
    {
        $this->importer()->importChanged($this->order(700.0), $this->stored->fresh(), forcedByHead: true);

        $this->assertSame(SewingCostSource::HeadProduction, $this->product->fresh()->actualSewingCost->source);
    }

    public function testSameOneCPriceIsNotWrittenTwice(): void
    {
        $before = $this->product->sewingCosts()->count();

        $this->importer()->importChanged($this->order(630.0), $this->stored->fresh(), forcedByHead: true);
        $this->importer()->importChanged($this->order(630.0), $this->stored->fresh(), forcedByHead: true);

        $this->assertSame($before, $this->product->sewingCosts()->count());
    }

    public function testOrderIsNotChangedWhileOneCPriceStaysTheSame(): void
    {
        $this->assertFalse($this->detector()->hasChanged($this->order(630.0), $this->stored->fresh()));
    }

    public function testNewOneCPriceIsStillAChange(): void
    {
        $this->assertTrue($this->detector()->hasChanged($this->order(650.0), $this->stored->fresh()));
    }

    public function testProductPickerFollowsTheSameRule(): void
    {
        $cost = app(ProductCost::class)->settle($this->product->fresh(), 650.0, null, User::factory()->create());

        $this->assertSame(700.0, $cost);
    }

    private function importer(): ProductionOrderImporter
    {
        return app(ProductionOrderImporter::class);
    }

    private function detector(): OrderChangeDetector
    {
        return app(OrderChangeDetector::class);
    }

    private function order(float $cost): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'И0000000600',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Цех Ленинский',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-09-02'),
            responsibleGuid: null,
            responsibleName: null,
            items: [new SourceOrderItem('Китель парадный «Кадет» р.44/164', 'КУР319', 'тёмно-синий/красный', 12.0, $cost)],
            additionalWorks: []
        );
    }
}
