<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\ProductivityOperation;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\OrderImport;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class SampleOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-09 08:00:00'));
    }

    public function testEmptySampleOffersQuantityAndPriceInReview(): void
    {
        $source = $this->sample();
        $order = app(ProductionOrderImporter::class)->importNew($source);
        $this->assertSame('Образец', $order->product_name);
        $this->assertSame([ManualReviewReason::SampleWithoutProducts], $order->manualReviews()->pluck('reason')->all());
        $this->assertSame('Образец', $order->items()->first()->product->nomenclature->name);
        $this->assertSame(0, $order->items()->sum('quantity'));
        $this->assertSame([], $source->items);

        $this->actingAs(User::factory()->planner()->create())->get('/orders/review')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('waiting.0.productName', 'Образец')
                ->where('waiting.0.reasons.0.code', 'sampleWithoutProducts')
                ->where('waiting.0.oneTimeCost.quantity', 0)
                ->where('canFinish', false));
    }

    public function testUnresolvedSampleBlocksPlanBuilding(): void
    {
        $order = app(ProductionOrderImporter::class)->importNew($this->sample());
        $this->productivity();
        $this->expectException(PendingManualReviewException::class);
        app(ProductionPlanBuilder::class)->build($order->newCollection([$order]));
    }

    public function testQuantityAndPriceResolveSampleAndAreUsedInPlan(): void
    {
        $order = app(ProductionOrderImporter::class)->importNew($this->sample());
        $this->actingAs(User::factory()->planner()->create());
        $this->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 350])
            ->assertSessionHasErrors('quantity');
        $this->assertTrue($order->manualReviews()->exists());
        $this->post("/orders/{$order->id}/one-time-cost", ['quantity' => 3])
            ->assertSessionHasErrors('sewing_cost');
        $this->post("/orders/{$order->id}/one-time-cost", ['quantity' => 3, 'sewing_cost' => 350])
            ->assertRedirect()->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertFalse($order->manualReviews()->exists());
        $this->assertSame(3, $order->items()->sum('quantity'));
        $this->productivity();
        $plan = app(ProductionPlanBuilder::class)->build($order->newCollection([$order]));
        $this->assertSame('Образец', $plan[$order->id]['item']['name']);
        $this->assertSame(3, $plan[$order->id]['item']['quantity']);
        $this->assertSame(350.0, $plan[$order->id]['item']['sewingCost']);
    }

    public function testRepeatedImportKeepsLocalQuantityAndCostWithoutFalseChanges(): void
    {
        $source = $this->sample();
        $importer = app(ProductionOrderImporter::class);
        $order = $importer->importNew($source);
        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['quantity' => 4, 'sewing_cost' => 275])
            ->assertSessionHasNoErrors();
        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged($source, $order->fresh()));
        $products = Product::count();

        $updated = $importer->importChanged($source, $order->fresh(), forcedByHead: true);
        $this->assertSame(4, $updated->one_time_quantity);
        $this->assertSame(275.0, $updated->one_time_sewing_cost);
        $this->assertSame(4, $updated->items()->sum('quantity'));
        $this->assertFalse($updated->manualReviews()->exists());
        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged($source, $updated->fresh()));
        $this->assertSame($products, Product::count());
    }

    public function testRegularEmptyOrderStillRequiresCorrectionInOneC(): void
    {
        $order = app(ProductionOrderImporter::class)->importNew($this->sample(['isSample' => false]));
        $this->assertNull($order->product_name);
        $this->assertFalse($order->items()->exists());
        $this->assertSame([ManualReviewReason::EmptyTableParts], $order->manualReviews()->pluck('reason')->all());
    }

    public function testRealProductsArePreservedWhenSampleFlagIsSet(): void
    {
        $source = $this->sample(['items' => [new SourceOrderItem('Тестовая куртка', 'КУР999', null, 5, 100)]]);
        $order = app(ProductionOrderImporter::class)->importNew($source);
        $this->assertSame('Тестовая куртка', $order->product_name);
        $this->assertSame('Тестовая куртка', $order->items()->first()->product->nomenclature->name);
        $this->assertFalse($order->manualReviews()->exists());
    }

    public function testSampleDoesNotBypassSalesApproval(): void
    {
        $source = new FakeOrderSource();
        $source->orders = collect([$this->sample(['approvedBySalesHead' => false])]);
        $this->app->instance(ProductionOrderSource::class, $source);
        app(OrderImport::class)->run(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-01-01'));
        $this->assertDatabaseCount('production_orders', 0);
    }

    public function testRemovingFlagOrAddingRealProductsIsDetected(): void
    {
        $source = $this->sample();
        $importer = app(ProductionOrderImporter::class);
        $order = $importer->importNew($source);
        $regular = $this->sample(['isSample' => false]);
        $this->assertTrue(app(OrderChangeDetector::class)->hasChanged($regular, $order->fresh()));
        $updated = $importer->importChanged($regular, $order->fresh(), forcedByHead: true);
        $this->assertFalse($updated->items()->exists());
        $this->assertSame([ManualReviewReason::EmptyTableParts], $updated->manualReviews()->pluck('reason')->all());

        $order = $importer->importChanged($source, $updated, forcedByHead: true);
        $real = $this->sample(['items' => [new SourceOrderItem('Тестовая куртка', 'КУР999', null, 5, 100)]]);
        $this->assertTrue(app(OrderChangeDetector::class)->hasChanged($real, $order->fresh()));
        $updated = $importer->importChanged($real, $order->fresh(), forcedByHead: true);
        $this->assertSame('Тестовая куртка', $updated->product_name);
        $this->assertFalse($updated->manualReviews()->exists());
    }

    public function testSampleWithEmbroideryKeepsItsInternalWork(): void
    {
        $source = $this->sample(['additionalWorks' => [new SourceOrderItem(
            'Вышивка', null, null, 3, null, true, specificationName: 'Тестовая вышивка', stitches: 3500
        )]]);
        $order = app(ProductionOrderImporter::class)->importNew($source);
        $this->assertSame(1, $order->internalOrders()->count());
        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['quantity' => 3, 'sewing_cost' => 350])
            ->assertSessionHasNoErrors();
        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged($source, $order->fresh()));
        $this->productivity();
        $orders = $order->newCollection([$order->fresh(), $order->internalOrders()->first()]);
        $plan = app(ProductionPlanBuilder::class)->build($orders);
        $this->assertCount(2, $plan);
        $this->assertSame(3, $plan[$order->internalOrders()->first()->id]['item']['quantity']);
    }

    private function sample(array $replace = []): SourceOrder
    {
        $source = new SourceOrder(
            orderNumber: 'И0000000790', orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-11-01 10:00:00'),
            department: 'Цех Ленинский', counterparty: 'Тестовый заказчик',
            desiredReadyAt: null, approvedBySalesHeadAt: null,
            responsibleGuid: null, responsibleName: null,
            items: [], additionalWorks: [], approvedBySalesHead: true, isSample: true
        );
        return new SourceOrder(...array_replace(get_object_vars($source), $replace));
    }

    private function productivity(): void
    {
        foreach ((new DepartmentMap())->workingSections() as $section) {
            foreach (ProductivityOperation::cases() as $operation) {
                WorkshopSectionAverageProductivity::factory()->for($section)->actual()->operation($operation)
                    ->create(['productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10]);
            }
        }
    }
}
