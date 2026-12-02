<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderArchive;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\ExecutedOrders;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class ExecutedOrdersTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-29 12:00:00'));
        $this->seed(WorkshopSeeder::class);

        $this->source = new FakeOrderSource();
        $this->app->instance(ProductionOrderSource::class, $this->source);
    }

    public function testOrderExecutedInOneCIsClosedWithItsInternalOrders(): void
    {
        $order = $this->order('И0000000348');
        $internal = $this->order('И0000000348выш', $this->section('Цех Ленинский', 'Участок вышивки'));
        $internal->parent_order_id = $order->id;
        $internal->save();

        $this->source->orders = collect([$this->sourceOrder('И0000000348', executed: true)]);
        $moment = CarbonImmutable::now();

        $closed = app(ExecutedOrders::class)->close($this->source, $moment);

        $this->assertSame(1, $closed);
        $this->assertTrue($moment->equalTo($order->fresh()->closed_at));
        $this->assertNotNull($internal->fresh()->closed_at);
        $this->assertSame(2, ProductionOrderArchive::query()->count());
        $this->assertNull(ProductionOrderArchive::where('production_order_id', $order->id)->value('closed_by_id'));
        $this->assertSame([['И0000000348', 2026]], $this->source->keys);
    }

    public function testOpenOrderInOneCStaysOpen(): void
    {
        $order = $this->order('И0000000348');
        $this->source->orders = collect([$this->sourceOrder('И0000000348', executed: false)]);

        $this->assertSame(0, app(ExecutedOrders::class)->close($this->source, CarbonImmutable::now()));
        $this->assertNull($order->fresh()->closed_at);
    }

    public function testCollisionIsClosedOnlyWhenBothAreExecuted(): void
    {
        $order = $this->order('И0000000180');
        $this->source->orders = collect([
            $this->sourceOrder('И0000000180', executed: true),
            $this->sourceOrder('И0000000180', executed: false)
        ]);

        app(ExecutedOrders::class)->close($this->source, CarbonImmutable::now());

        $this->assertNull($order->fresh()->closed_at);
    }

    public function testOrderMissingInOneCStaysOpen(): void
    {
        $order = $this->order('И0000000348');

        app(ExecutedOrders::class)->close($this->source, CarbonImmutable::now());

        $this->assertNull($order->fresh()->closed_at);
    }

    public function testQueueStartsFromTheClosingOfTheFirstOrder(): void
    {
        $this->setProductivity();

        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $first = $this->order('И0000000348', $section, '2026-09-01 09:00');
        $second = $this->order('И0000000349', $section, '2026-09-02 09:00');
        $this->currentPlan();

        $this->source->orders = collect([$this->sourceOrder('И0000000348', executed: true)]);
        $moment = CarbonImmutable::parse('2026-09-29 11:00:00');
        app(ExecutedOrders::class)->close($this->source, $moment);

        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::query()->inWork()->get());

        $this->assertArrayNotHasKey((string) $first->id, $contents);
        $this->assertTrue($moment->equalTo(CarbonImmutable::parse($contents[(string) $second->id]['sewingStartAt'])));
    }

    public function testImportCommandReportsClosedOrders(): void
    {
        $this->order('И0000000348');
        $this->source->orders = collect([$this->sourceOrder('И0000000348', executed: true)]);

        $this->artisan('orders:import', ['--from' => '2026-09-01', '--to' => '2026-09-30'])
            ->expectsOutputToContain('Закрыто по отметке «Заказ исполнен» в 1С: 1')
            ->assertExitCode(0);
    }

    private function order(string $number, ?WorkshopSection $section = null, string $createdAt = '2026-09-01 09:00'): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($section ?? $this->section('Цех ЧТЗ', 'Основной цех'))
            ->create([
                'order_number' => $number,
                'order_year' => 2026,
                'approved_by_manager_at' => $createdAt
            ]);

        $product = Product::factory()->create(['nomenclature_id' => Nomenclature::factory()->create()->id]);

        ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 1000.0
        ]);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10
        ]);

        return $order->refresh();
    }

    private function sourceOrder(string $number, bool $executed): SourceOrder
    {
        return new SourceOrder(
            orderNumber: $number,
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 09:00:00'),
            department: 'Цех ЧТЗ',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: null,
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: [],
            additionalWorks: [],
            isExecuted: $executed
        );
    }

    private function currentPlan(): void
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = User::factory()->planner()->create()->id;
        $plan->is_current = true;
        $plan->save();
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

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
