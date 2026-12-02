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
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\Planning\StartFreeze;
use Database\Seeders\WorkshopSeeder;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTIVITY = 10000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->actingAs(User::factory()->planner()->create());
    }

    public function testMovedOrderLeavesItsOldSection(): void
    {
        $this->setProductivity();

        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $this->startedOrder($chtz);
        $order = $this->order($chtz);
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $this->currentPlanOf(ProductionOrder::all());

        $response = $this->preview($order, $target);

        $response->assertOk();

        $moved = collect($response->json('orders'))->firstWhere('productionOrderId', $order->id);

        $this->assertSame($target->id, $moved['workshopSectionId']);
        $this->assertNotNull($moved['sewingStartAt']);
    }

    public function testUnallocatedOrderLeavesTheColumnWhenPlaced(): void
    {
        $this->setProductivity();

        $order = $this->order((new DepartmentMap())->distributionSection());
        $target = $this->section('Цех Ленинский', 'Основной цех');

        $this->currentPlanOf(ProductionOrder::all());

        $response = $this->preview($order, $target);

        $response->assertOk();
        $response->assertJsonCount(0, 'unallocated');
        $response->assertJsonCount(1, 'orders');
    }

    public function testNothingIsWrittenToTheDatabase(): void
    {
        $this->setProductivity();

        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $this->startedOrder($chtz);
        $order = $this->order($chtz);
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $this->currentPlanOf(ProductionOrder::all());

        $this->preview($order, $target)->assertOk();

        $this->assertSame(
            $order->workshop_section_id,
            $order->fresh()->workshop_section_id,
            'Перенос не сохраняется до кнопки «Сохранить план»'
        );
    }

    public function testAllocatedOrderStartsOnNextWorkingDayAfterAnOldQueue(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-01 10:00:00'));
        $this->setProductivity();
        $target = $this->section('Цех ЧТЗ', 'Основной цех');
        $standing = $this->order($target, now()->subDays(10));
        $moving = $this->order((new DepartmentMap())->distributionSection(), now()->subDay());
        $plan = $this->currentPlanOf(ProductionOrder::all());
        $oldStart = $plan->contents_plan[(string) $standing->id]['sewingStartAt'];

        // Пятница: очередь давно закончилась, следующий рабочий день — понедельник.
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-16 10:00:00'));
        $response = $this->preview($moving, $target)->assertOk();
        $orders = collect($response->json('orders'))->keyBy('productionOrderId');

        $this->assertSame('2026-10-19T08:00:00+05:00', $orders[$moving->id]['sewingStartAt']);
        $this->assertSame($oldStart, $orders[$standing->id]['sewingStartAt']);
        $this->assertSame($target->id, $orders[$moving->id]['workshopSectionId']);
        $this->assertSame($moving->workshop_section_id, $moving->fresh()->workshop_section_id);
    }

    public function testOrdersOutsideThePlanAreNotRecalculated(): void
    {
        $this->setProductivity();

        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $this->startedOrder($chtz);
        $planned = $this->order($chtz, now()->subDays(5));

        $this->currentPlanOf(ProductionOrder::all());

        // Заказ приехал из 1С уже после сохранения плана: в план его заводит
        // начальник производства, сам собой он туда не попадает.
        $late = $this->order($chtz, now()->subDays(2));

        $response = $this->preview($planned, $this->section('Цех АМЗ', 'Поток пошива спецодежды'));

        $response->assertOk();
        $response->assertJsonCount(2, 'orders');
        $this->assertNotContains($late->id, collect($response->json('orders'))->pluck('productionOrderId')->all());
    }

    public function testShiftedOrdersAreReported(): void
    {
        $this->setProductivity();

        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $amz = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        // Даты создания заданы явно: очередь участка строится по ним, и со
        // случайными датами перенесённый заказ то двигал бы соседа, то нет.
        $this->startedOrder($chtz);
        $this->startedOrder($amz);
        $standing = $this->order($amz, now()->subDays(2));
        $moving = $this->order($chtz, now()->subDays(5));

        $this->currentPlanOf(ProductionOrder::all());

        $response = $this->preview($moving, $amz);

        $response->assertOk();

        $shifted = collect($response->json('shifted'));

        $this->assertNotEmpty($shifted);
        $this->assertContains($standing->order_number, $shifted->pluck('orderNumber')->all());
        // По id экран помечает сдвинутый заказ на диаграмме.
        $this->assertContains($standing->id, $shifted->pluck('productionOrderId')->all());
    }

    /**
     * План сохранили утром, двигают днём: очереди начинаются от текущего
     * момента, но сдвинутыми считаются только те, кого подвинул перенос.
     */
    public function testTimePassedSinceSavingIsNotAShift(): void
    {
        $this->setProductivity();

        $chtz = $this->section('Цех ЧТЗ', 'Основной цех');
        $amz = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $this->startedOrder($chtz);
        $this->startedOrder($amz);
        $standing = $this->order($amz, now()->subDays(2));
        $moving = $this->order($chtz, now()->subDays(5));
        $untouched = $this->order($this->section('Цех Ленинский', 'Основной цех'), now()->subDays(3));

        $this->currentPlanOf(ProductionOrder::all());

        $this->travel(3)->hours();

        $numbers = collect($this->preview($moving, $amz)->assertOk()->json('shifted'))
            ->pluck('orderNumber')
            ->all();

        $this->assertContains($standing->order_number, $numbers);
        $this->assertNotContains($untouched->order_number, $numbers);
    }

    public function testMissingProductivityAnswersWithAnExplanation(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));

        $this->planWith([$order->id]);

        $this->preview($order, $order->workshopSection)
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'производительность'));
    }

    public function testPreviewWithoutACurrentPlanIsRejected(): void
    {
        $this->setProductivity();

        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));

        $this->preview($order, $this->section('Цех АМЗ', 'Поток пошива спецодежды'))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Действующего плана нет'));
    }

    public function testUnknownSectionIsRejected(): void
    {
        $this->setProductivity();

        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));

        $this->currentPlanOf(ProductionOrder::all());

        $this->postJson('/plan/preview', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => 999999]
            ]
        ])->assertStatus(422);
    }

    private function preview(ProductionOrder $order, WorkshopSection $target)
    {
        return $this->postJson('/plan/preview', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ]);
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function currentPlanOf(Collection $orders): ProductionPlan
    {
        return $this->storePlan(app(ProductionPlanBuilder::class)->build($orders));
    }

    /**
     * План из одних ключей — для случаев, когда собрать его билдером нельзя.
     *
     * @param  array<int, int>  $orderIds
     */
    private function planWith(array $orderIds): ProductionPlan
    {
        $contents = [];

        foreach ($orderIds as $id) {
            $contents[(string) $id] = ['productionOrderId' => $id];
        }

        return $this->storePlan($contents);
    }

    /**
     * @param  array<string, array<string, mixed>>  $contents
     */
    private function storePlan(array $contents): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => $contents
        ]);

        $plan->user_id = User::factory()->create()->id;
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
    private function order(WorkshopSection $section, ?DateTimeInterface $createdAt = null, int $shifts = 1): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($section)
            ->create($createdAt === null ? [] : ['approved_by_manager_at' => $createdAt]);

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
