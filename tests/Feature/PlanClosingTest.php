<?php

namespace Tests\Feature;

use App\Enums\PlanningRelease;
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
use App\Support\Planning\PlanningLock;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlanClosingTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-29 12:00:00'));

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();

        $this->planner = User::factory()->planner()->create();
        $this->actingAs($this->planner);

        app(PlanningLock::class)->start($this->planner);
    }

    public function testClosedOrderLeavesThePlanAndItsQueueStartsFromTheClosing(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $first = $this->order($section, '2026-09-01 09:00');
        $second = $this->order($section, '2026-09-02 09:00');
        $plan = $this->currentPlan();

        $this->assertLessThan(
            $plan->contents_plan[(string) $second->id]['position'],
            $plan->contents_plan[(string) $first->id]['position']
        );

        $closedAt = CarbonImmutable::parse('2026-09-29 10:30:00');

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $first->id, 'closedAt' => $closedAt->toIso8601String()]]
        ])->assertOk();

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertArrayNotHasKey((string) $first->id, $saved->contents_plan);
        $this->assertTrue(
            $closedAt->equalTo(CarbonImmutable::parse($saved->contents_plan[(string) $second->id]['sewingStartAt']))
        );

        $first->refresh();
        $fact = ProductionOrderArchive::where('production_order_id', $first->id)->firstOrFail();

        $this->assertTrue($closedAt->equalTo($first->closed_at));
        $this->assertTrue($closedAt->equalTo($fact->sewing_end_at));
        $this->assertSame($section->id, $fact->workshop_section_id);
        $this->assertSame($this->planner->id, $fact->closed_by_id);
        $this->assertNotNull($fact->ready_at);
        $this->assertFalse(ProductionOrder::inWork()->whereKey($first->id)->exists());
    }

    public function testClosingTimeFromTheBrowserIsStoredInTheAppTimezone(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $order->id, 'closedAt' => '2026-09-29T05:30:00.000Z']]
        ])->assertOk();

        $expected = CarbonImmutable::parse('2026-09-29T05:30:00Z')
            ->setTimezone(config('app.timezone'))
            ->format('Y-m-d H:i:s');

        $this->assertSame($expected, DB::table('production_orders')->where('id', $order->id)->value('closed_at'));
    }

    public function testClosedOrderKeepsTheFinishingDaysFromItsPlanAndSkipsWeekend(): void
    {
        $setting = app(\App\Support\Planning\FinishingOperationsSetting::class);
        $setting->set(true, 1, $this->planner);
        $order = $this->order($this->section('Цех Ленинский', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();
        // Изменение настройки после сборки не меняет хвост сохранённого плана.
        $setting->set(false, 2, $this->planner);
        $moment = CarbonImmutable::parse('2026-10-02 15:00:00');

        app(\App\Support\Planning\OrderClosings::class)->record(
            $plan, ProductionOrder::whereKey($order->id)->get(), [$order->id => $moment], $this->planner
        );

        $archive = ProductionOrderArchive::where('production_order_id', $order->id)->firstOrFail();
        $this->assertSame('2026-10-05 15:00:00', $archive->ready_at->format('Y-m-d H:i:s'));
    }

    public function testClosingNotTheFirstOrderKeepsTheQueueStart(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $first = $this->order($section, '2026-09-01 09:00');
        $second = $this->order($section, '2026-09-02 09:00');
        $plan = $this->currentPlan();
        $start = $plan->contents_plan[(string) $first->id]['sewingStartAt'];

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $second->id, 'closedAt' => '2026-09-29T11:00:00+05:00']]
        ])->assertOk();

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertSame($start, $saved->contents_plan[(string) $first->id]['sewingStartAt']);
        $this->assertArrayNotHasKey((string) $second->id, $saved->contents_plan);
    }

    public function testPreviewShowsTheClosingWithoutSavingIt(): void
    {
        $first = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();

        $response = $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $first->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ])->assertOk();

        $this->assertSame([], collect($response->json('orders'))->where('productionOrderId', $first->id)->all());

        $closed = $response->json('closed');
        $this->assertCount(1, $closed);
        $this->assertSame($first->id, $closed[0]['productionOrderId']);
        $this->assertTrue($closed[0]['isClosed']);
        $this->assertNull($closed[0]['readyAt']);
        $this->assertSame($this->planner->name, $closed[0]['closedByName']);
        $this->assertTrue(
            CarbonImmutable::parse('2026-09-29T10:30:00+05:00')->equalTo(CarbonImmutable::parse($closed[0]['sewingEndAt']))
        );
        $this->assertTrue(
            CarbonImmutable::parse($plan->contents_plan[(string) $first->id]['sewingStartAt'])
                ->min(CarbonImmutable::parse('2026-09-29T10:30:00+05:00'))
                ->equalTo(CarbonImmutable::parse($closed[0]['sewingStartAt']))
        );

        $this->assertNull($first->fresh()->closed_at);
        $this->assertSame(0, ProductionOrderArchive::query()->count());
        $this->assertTrue($plan->fresh()->is_current);
    }

    public function testClosingInTheFutureIsRefused(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $order->id, 'closedAt' => '2026-09-29T18:00:00+05:00']]
        ])->assertStatus(422)->assertJsonValidationErrors('closings.0.closedAt');

        $this->assertNull($order->fresh()->closed_at);
    }

    public function testOrderOutsideThePlanCannotBeClosed(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();
        $stranger = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-03 09:00');

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $stranger->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ])->assertStatus(422)->assertJsonValidationErrors('closings');
    }

    public function testInternalOrdersCloseWithTheirSewingOrder(): void
    {
        $parent = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $internal = $this->internal($parent);
        $plan = $this->currentPlan();

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $parent->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ])->assertOk();

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertNotNull($internal->fresh()->closed_at);
        $this->assertArrayNotHasKey((string) $internal->id, $saved->contents_plan);
        $this->assertSame(2, ProductionOrderArchive::query()->count());
    }

    public function testInternalOrderCannotBeClosedAlone(): void
    {
        $parent = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $internal = $this->internal($parent);
        $plan = $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $internal->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ])->assertStatus(422)->assertJsonValidationErrors('closings');

        $this->assertNull($internal->fresh()->closed_at);
    }

    public function testClosedOrderIsNotWrittenTo1C(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [['productionOrderId' => $order->id, 'workshopSectionId' => $this->section('Цех АМЗ', 'Поток пошива спецодежды')->id]],
            'closings' => [['productionOrderId' => $order->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ])->assertOk();

        $this->assertSame([], $this->departmentSync->written);
        $this->assertSame($this->section('Цех ЧТЗ', 'Основной цех')->id, $order->fresh()->workshop_section_id);
    }

    public function testClosingOutsidePlanningModeIsRefused(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-01 09:00');
        $plan = $this->currentPlan();

        app(PlanningLock::class)->release($this->planner, PlanningRelease::Cancelled);

        $closing = [
            'basePlanId' => $plan->id,
            'moves' => [],
            'closings' => [['productionOrderId' => $order->id, 'closedAt' => '2026-09-29T10:30:00+05:00']]
        ];

        $this->postJson('/plan/preview', $closing)
            ->assertForbidden()
            ->assertJsonPath('message', 'Закрыть заказ можно только в режиме планирования');

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/preview', $closing)
            ->assertForbidden();
    }

    private function internal(ProductionOrder $parent): ProductionOrder
    {
        $internal = $this->order($this->section('Цех Ленинский', 'Участок вышивки'), '2026-09-01 09:00');
        $internal->order_number = $parent->order_number . ProductionOrder::EMBROIDERY_SUFFIX;
        $internal->parent_order_id = $parent->id;
        $internal->work_amount = 5000;
        $internal->save();

        return $internal;
    }

    private function currentPlan(): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = $this->planner->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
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

    private function order(WorkshopSection $section, string $createdAt): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create([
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

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
