<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Enums\RoleCode;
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
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class StartFreezeTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    private WorkshopSection $section;

    /** @var ProductionOrder[] */
    private array $orders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();
        config(['plan.mesz_shifts' => 2]);
        config(['plan.started_order_lock_enabled' => true]);

        $this->planner = User::factory()->planner()->create();
        $this->section = $this->section('Цех ЧТЗ', 'Основной цех');

        // План собран в понедельник: очередь ЧТЗ — вт 29.09, ср 30.09, чт 01.10, пт 02.10.
        $this->travelTo(CarbonImmutable::parse('2026-09-28 10:00'));
        $this->orders = [
            $this->order(5),
            $this->order(4),
            $this->order(3),
            $this->order(2)
        ];
        $this->currentPlan();

        // Сегодня среда: незакрытый первый занимает её до конца,
        // второй теперь начинается в четверг. МЭСЗ = 2: граница — четверг 00:00.
        $this->travelTo(CarbonImmutable::parse('2026-09-30 10:00'));
    }

    public function testBoundaryIsStartOfSecondWorkingShift(): void
    {
        $freeze = app(StartFreeze::class);

        $this->assertSame('2026-10-01', $freeze->boundary($this->section, now()->toImmutable())->format('Y-m-d'));
    }

    public function testWeekendIsNotCounted(): void
    {
        $freeze = app(StartFreeze::class);

        $this->assertSame(
            '2026-10-06',
            $freeze->boundary($this->section, CarbonImmutable::parse('2026-10-03 10:00'))->format('Y-m-d')
        );
    }

    public function testOnlyCurrentOrderIsFrozenAfterOverdueQueueMovesForward(): void
    {
        [$started] = $this->orders;

        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', $this->payload([]))
            ->assertOk()
            ->assertJsonPath('frozenOrderIds', [$started->id]);
    }

    public function testFrozenOrderCannotBeMoved(): void
    {
        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[0], 3)]))
            ->assertStatus(422)
            ->assertJsonPath('message', StartFreeze::MOVE_FROZEN);
    }

    public function testOrderCannotBePutBeforeFrozen(): void
    {
        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[3], 0)]))
            ->assertStatus(422)
            ->assertJsonPath('message', StartFreeze::BEFORE_FROZEN);
    }

    public function testOrderCanBePutRightAfterFrozen(): void
    {
        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[3], 1)]))->assertOk();
    }

    public function testNotFrozenOrderMovesToAnotherSection(): void
    {
        $this->actingAs($this->planner);
        $other = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $this->postJson('/plan/preview', $this->payload([
            ['productionOrderId' => $this->orders[2]->id, 'workshopSectionId' => $other->id, 'position' => 0]
        ]))->assertOk();
    }

    public function testDirectorMovesFrozenOrder(): void
    {
        $this->actingAs(User::factory()->role(RoleCode::Director)->create());

        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[0], 3)]))->assertOk();
    }

    public function testZeroShiftsLiftTheBan(): void
    {
        config(['plan.mesz_shifts' => 0]);
        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[0], 3)]))
            ->assertOk()
            ->assertJsonPath('frozenOrderIds', []);
    }

    public function testDisabledFlagAllowsMovingStartedOrderAndShowsNoFrozenIds(): void
    {
        config(['plan.started_order_lock_enabled' => false]);
        $this->actingAs($this->planner);
        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[0], 3)]))
            ->assertOk()->assertJsonPath('frozenOrderIds', []);
        $this->postJson('/plan/preview', $this->payload([$this->move($this->orders[3], 0)]))->assertOk();
        app(PlanningLock::class)->start($this->planner);
        $this->postJson('/plan/save', $this->payload([$this->move($this->orders[0], 3)]))
            ->assertOk()->assertJsonPath('frozenOrderIds', []);
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page->where('frozenOrderIds', []));
    }

    public function testPossibleOrderCannotBePutBeforeFrozen(): void
    {
        $this->actingAs($this->planner);
        $product = ProductionOrderItem::query()->where('production_order_id', $this->orders[0]->id)->first()->product;

        $this->postJson('/plan/preview', $this->payload([]) + ['possibleOrders' => [[
            'key' => 'p1',
            'productId' => $product->id,
            'quantity' => 1,
            'workshopSectionId' => $this->section->id,
            'position' => 0
        ]]])
            ->assertStatus(422)
            ->assertJsonPath('message', StartFreeze::BEFORE_FROZEN);
    }

    public function testSaveRefusesFrozenMove(): void
    {
        $this->actingAs($this->planner);
        app(PlanningLock::class)->start($this->planner);

        $this->postJson('/plan/save', $this->payload([$this->move($this->orders[0], 3)]))
            ->assertStatus(422)
            ->assertJsonPath('message', StartFreeze::MOVE_FROZEN);
    }

    public function testScreenKnowsFrozenOrders(): void
    {
        $this->actingAs($this->planner);

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('frozenOrderIds', [$this->orders[0]->id]));
    }

    /**
     * @param  array<int, array<string, mixed>>  $moves
     * @return array<string, mixed>
     */
    private function payload(array $moves): array
    {
        return [
            'basePlanId' => ProductionPlan::where('is_current', true)->value('id'),
            'moves' => $moves
        ];
    }

    /**
     * @return array<string, int>
     */
    private function move(ProductionOrder $order, int $position): array
    {
        return [
            'productionOrderId' => $order->id,
            'workshopSectionId' => $this->section->id,
            'position' => $position
        ];
    }

    private function currentPlan(): void
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = $this->planner->id;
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
                    ->create(['productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10]);
            }
        }
    }

    private function order(int $daysAgo): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($this->section)
            ->create(['approved_by_manager_at' => now()->subDays($daysAgo)]);

        $product = Product::factory()->create(['nomenclature_id' => Nomenclature::factory()->create()->id]);

        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => 1000.0]);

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
