<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Planning\PlanningLock;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\Planning\StartFreeze;
use Database\Seeders\WorkshopSeeder;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QueuePositionsTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTIVITY = 10000;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();

        $this->planner = User::factory()->planner()->create();
        $this->actingAs($this->planner);

        app(PlanningLock::class)->start($this->planner);
    }

    public function testQueueFollowsCreationDateUntilSomebodyMovesAnOrder(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $first = $this->order($section, now()->subDays(5));
        $second = $this->order($section, now()->subDays(3));
        $third = $this->order($section, now()->subDay());

        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        $this->assertSame(1, $contents[(string) $first->id]['position']);
        $this->assertSame(2, $contents[(string) $second->id]['position']);
        $this->assertSame(3, $contents[(string) $third->id]['position']);
    }

    public function testOrderIsInsertedInTheMiddleOfTheQueue(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $first = $this->order($section, now()->subDays(5));
        $second = $this->order($section, now()->subDays(3));
        $latest = $this->order($section, now()->subDay());

        $this->currentPlan();

        // Самый свежий заказ ставится вторым, между двумя старыми.
        $response = $this->postJson('/plan/preview', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                [
                    'productionOrderId' => $latest->id,
                    'workshopSectionId' => $section->id,
                    'position' => 1
                ]
            ]
        ]);

        $response->assertOk();

        $positions = collect($response->json('orders'))
            ->pluck('position', 'productionOrderId');

        $this->assertSame(1, $positions[$first->id]);
        $this->assertSame(2, $positions[$latest->id]);
        $this->assertSame(3, $positions[$second->id]);
    }

    public function testInsertedOrderKeepsItsPlaceAfterSaving(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $this->startedOrder($section);
        $this->order($section, now()->subDays(5));
        $latest = $this->order($section, now()->subDay());

        $this->currentPlan();

        // Место 1 — сразу за запущенным в работу заказом.
        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                [
                    'productionOrderId' => $latest->id,
                    'workshopSectionId' => $section->id,
                    'position' => 1
                ]
            ]
        ])->assertOk();

        $this->assertSame(20, $latest->fresh()->queue_position);

        // План, собранный заново, ставит его туда же: порядок держат номера,
        // а не даты.
        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        $this->assertSame(2, $contents[(string) $latest->id]['position']);
    }

    public function testNewOrderGoesToTheEndOfARenumberedQueue(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $started = $this->startedOrder($section);
        $old = $this->order($section, now()->subDays(5));
        $moved = $this->order($section, now()->subDay());

        $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $moved->id, 'workshopSectionId' => $section->id, 'position' => 1]
            ]
        ])->assertOk();

        // Заказ приехал из 1С позже всех и номера очереди не имеет.
        $fresh = $this->order($section, now()->subDays(10));

        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        $this->assertSame(1, $contents[(string) $started->id]['position']);
        $this->assertSame(2, $contents[(string) $moved->id]['position']);
        $this->assertSame(3, $contents[(string) $old->id]['position']);
        $this->assertSame(4, $contents[(string) $fresh->id]['position']);
        $this->assertNull($fresh->fresh()->queue_position);
    }

    /**
     * Найдено 2026-09-27: два заказа из «Распределения» подряд в конец
     * очереди — второй не должен сдвигать первый. Место каждого переноса
     * экран считает по раскладке после предыдущего.
     */
    public function testTwoOrdersAppendedOneAfterAnotherKeepTheirOrder(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $distribution = app(DepartmentMap::class)->distributionSection();

        $this->order($section, now()->subDays(5));
        $this->order($section, now()->subDays(3));

        // Оба старше заказов участка: по дате они встали бы в начало очереди.
        $first = $this->order($distribution, now()->subDays(20));
        $second = $this->order($distribution, now()->subDays(10));

        $this->currentPlan();

        $contents = $this->postJson('/plan/preview', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $first->id, 'workshopSectionId' => $section->id, 'position' => 2],
                ['productionOrderId' => $second->id, 'workshopSectionId' => $section->id, 'position' => 3],
            ]
        ])->assertOk()->json('orders');

        $positions = collect($contents)->pluck('position', 'productionOrderId');

        $this->assertSame(3, $positions[$first->id]);
        $this->assertSame(4, $positions[$second->id]);
    }

    public function testMoveToAnotherSectionTakesTheGivenPlace(): void
    {
        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $amz = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $this->startedOrder($chtz);
        $this->startedOrder($amz);
        $standing = $this->order($amz, now()->subDays(5));
        $moving = $this->order($chtz, now()->subDay());

        $this->currentPlan();

        $response = $this->postJson('/plan/preview', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $moving->id, 'workshopSectionId' => $amz->id, 'position' => 1]
            ]
        ]);

        $response->assertOk();

        $positions = collect($response->json('orders'))->pluck('position', 'productionOrderId');

        $this->assertSame(2, $positions[$moving->id]);
        $this->assertSame(3, $positions[$standing->id]);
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
                        'productivity' => $operation === ProductivityOperation::Sewing
                            ? self::PRODUCTIVITY
                            : 10
                    ]);
            }
        }
    }

    /**
     * Заказ, уже запущенный в работу: создан раньше всех, поэтому стоит в
     * очереди участка первым, и шьётся ровно МЭСЗ смен. Заказы за ним лежат
     * дальше МЭСЗ — их по правилам переносить можно в любой день недели.
     */
    private function startedOrder(WorkshopSection $section): ProductionOrder
    {
        return $this->order($section, now()->subMonth(), app(StartFreeze::class)->shifts());
    }

    /**
     * @param  int  $shifts  сколько смен шьётся заказ: 1000 ₽ × 10 шт. — одна смена при PRODUCTIVITY
     */
    private function order(WorkshopSection $section, DateTimeInterface $createdAt, int $shifts = 1): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($section)
            ->create(['approved_by_manager_at' => $createdAt]);

        $nomenclature = Nomenclature::factory()->create();
        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 1000.0
        ]);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10 * $shifts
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

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }
}
