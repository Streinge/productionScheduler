<?php

namespace Tests\Feature;

use App\Enums\NomenclatureKind;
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
use App\Support\WorkShift;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PossibleOrderPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private WorkshopSection $section;

    private ProductionOrder $order;

    private ?Product $possibleProduct = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();

        $this->manager = User::factory()->manager()->create(['name' => 'Петров']);
        $this->section = $this->section('Цех ЧТЗ', 'Основной цех');
        $this->order = $this->order($this->section);
        $this->storeCurrentPlan();
    }

    public function testPossibleOrderGoesToTheEndOfItsSectionQueue(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1')]))
            ->assertOk();

        $lines = collect($response->json('orders'))->keyBy(fn ($line) => $line['possibleKey'] ?? $line['productionOrderId']);
        $real = $lines[$this->order->id];
        $possible = $lines['p1'];

        $this->assertFalse($real['isPossible']);
        $this->assertTrue($possible['isPossible']);
        $this->assertNull($possible['productionOrderId']);
        $this->assertSame(2, $possible['position']);
        // Встаёт сразу за последним заказом — с ближайшего рабочего момента
        // смены 08–20 (решение пользователя 2026-10-02).
        $this->assertSame(
            WorkShift::align(CarbonImmutable::parse($real['sewingEndAt']), $this->section->schedule)->toIso8601String(),
            $possible['sewingStartAt']
        );
        $this->assertSame('ООО Ромашка', $possible['counterparty']);
        $this->assertSame('Срочно к зиме', $possible['comment']);
        $this->assertSame('Петров', $possible['managerName']);
        $this->assertSame('2026-12-01', $possible['desiredReadyAt']);
        $this->assertSame(200, $possible['item']['quantity']);
        $this->assertSame(540, $possible['item']['sewingCost']);
    }

    public function testSeveralPossibleOrdersQueueInTheOrderAdded(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1'), $this->possible('p2')]))
            ->assertOk();

        $lines = collect($response->json('orders'))->whereNotNull('possibleKey')->keyBy('possibleKey');

        $this->assertSame(2, $lines['p1']['position']);
        $this->assertSame(3, $lines['p2']['position']);
        $this->assertSame($lines['p1']['sewingEndAt'], $lines['p2']['sewingStartAt']);
    }

    public function testEmptySectionStartsThePossibleOrderFromQueueStart(): void
    {
        $empty = $this->section('Цех Ленинский', 'Основной цех');

        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['workshopSectionId' => $empty->id])]))
            ->assertOk();

        $possible = collect($response->json('orders'))->firstWhere('possibleKey', 'p1');

        $this->assertSame(1, $possible['position']);
        $this->assertNotNull($possible['readyAt']);
    }

    public function testPossibleOrderDoesNotShiftRealOrdersInItsWarningList(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1')]))
            ->assertOk()
            ->assertJsonCount(0, 'shifted');
    }

    public function testDistributionIsNotAllowed(): void
    {
        $distribution = (new DepartmentMap())->distributionSection();

        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['workshopSectionId' => $distribution->id])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['possibleOrders.0.workshopSectionId' => 'Возможный заказ ставится только на пошивной участок.']);
    }

    public function testEmbroideryIsNotAllowed(): void
    {
        $embroidery = $this->section('Цех Ленинский', 'Участок вышивки');

        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['workshopSectionId' => $embroidery->id])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['possibleOrders.0.workshopSectionId' => 'Возможный заказ ставится только на пошивной участок.']);
    }

    public function testPossibleOrderIsSewingTyped(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1')]))
            ->assertOk();

        $this->assertSame('workwear', collect($response->json('orders'))->firstWhere('possibleKey', 'p1')['orderType']);
    }

    public function testPossibleOrderDroppedBeforeRealOrderShiftsIt(): void
    {
        // Перед заказом участка стоит запущенный в работу: сам заказ лежит
        // дальше МЭСЗ, и ставить перед ним можно в любой день недели.
        $this->order($this->section, app(StartFreeze::class)->shifts())
            ->update(['approved_by_manager_at' => now()->subMonth()]);
        ProductionPlan::query()->update(['is_current' => false]);
        $this->storeCurrentPlan();

        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['position' => 1])]))
            ->assertOk();

        $lines = collect($response->json('orders'))->keyBy(fn ($line) => $line['possibleKey'] ?? $line['productionOrderId']);

        $this->assertSame(2, $lines['p1']['position']);
        $this->assertSame(3, $lines[$this->order->id]['position']);
        $this->assertSame($lines['p1']['sewingEndAt'], $lines[$this->order->id]['sewingStartAt']);
        $this->assertSame([$this->order->id], collect($response->json('shifted'))->pluck('productionOrderId')->all());
    }

    public function testPossibleOrderMovedToAnotherSection(): void
    {
        $other = $this->section('Цех АМЗ', 'Поток пошива спецодежды');

        $response = $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['workshopSectionId' => $other->id, 'position' => 5])]))
            ->assertOk();

        $possible = collect($response->json('orders'))->firstWhere('possibleKey', 'p1');

        $this->assertSame($other->id, $possible['workshopSectionId']);
        $this->assertSame(1, $possible['position']);
    }

    public function testProductWithoutCostIsRefused(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['productId' => $product->id])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('possibleOrders.0.productId');
    }

    public function testServiceIsRefused(): void
    {
        $service = $this->pricedProduct('Нанесение логотипа', NomenclatureKind::Service);

        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1', ['productId' => $service->id])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['possibleOrders.0.productId' => 'Изделие для возможного заказа не найдено.']);
    }

    public function testRepeatedKeysAreRefused(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/plan/preview', $this->payload([$this->possible('p1'), $this->possible('p1')]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('possibleOrders.0.key');
    }

    public function testVariantKeepsPossibleOrdersInItsSnapshotOnly(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/plan/variant', $this->payload([$this->possible('p1')]))
            ->assertOk();

        $variant = ProductionPlan::findOrFail($response->json('planId'));
        $line = $variant->contents_plan['possible-p1'];

        $this->assertTrue($line['isPossible']);
        $this->assertFalse($line['movedByAuthor']);
        $this->assertFalse($line['shiftedFromBase']);
        $this->assertSame(1, ProductionOrder::count());
    }

    public function testVariantWithPossibleOrderCannotBeAgreed(): void
    {
        $other = User::factory()->manager()->create();
        $variantId = $this->actingAs($this->manager)
            ->postJson('/plan/variant', $this->payload([$this->possible('p1')]))
            ->json('planId');

        $this->actingAs($other)
            ->post("/plan/variant/{$variantId}/agree")
            ->assertSessionHasErrors('variant');

        $this->assertNull(
            ProductionPlan::findOrFail($variantId)->coordinators()->where('user_id', $other->id)->value('approved_at')
        );
    }

    public function testVariantWithPossibleOrderCannotBeApprovedEvenIfAllAgreed(): void
    {
        $planner = User::factory()->planner()->create();
        $variantId = $this->actingAs($this->manager)
            ->postJson('/plan/variant', $this->payload([$this->possible('p1')]))
            ->json('planId');
        $variant = ProductionPlan::findOrFail($variantId);
        $variant->coordinators()->update(['approved_at' => now()]);

        $this->actingAs($planner)
            ->post("/plan/variant/{$variantId}/approve")
            ->assertSessionHasErrors('variant');

        $this->assertFalse((bool) $variant->fresh()->is_current);
    }

    public function testSaveWithPossibleOrderIsRefused(): void
    {
        $planner = User::factory()->planner()->create();
        app(PlanningLock::class)->start($planner);
        $before = ProductionPlan::count();

        $this->actingAs($planner)
            ->postJson('/plan/save', $this->payload([$this->possible('p1')]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Сохранение плана с возможным заказом невозможно — уберите возможные заказы с экрана');

        $this->assertSame($before, ProductionPlan::count());
    }

    public function testPreviewWithoutPossibleOrdersStillWorks(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertOk()
            ->assertJsonCount(1, 'orders');
    }

    /**
     * @param  array<int, array<string, mixed>>  $possible
     * @return array<string, mixed>
     */
    private function payload(array $possible): array
    {
        return ['basePlanId' => $this->currentPlanId(), 'moves' => [], 'possibleOrders' => $possible];
    }

    /**
     * @return array<string, mixed>
     */
    private function possible(string $key, array $overrides = []): array
    {
        $this->possibleProduct ??= $this->pricedProduct('Костюм Дока');

        return array_merge([
            'key' => $key,
            'productId' => $this->possibleProduct->id,
            'quantity' => 200,
            'workshopSectionId' => $this->section->id,
            'desiredReadyAt' => '2026-12-01',
            'counterparty' => 'ООО Ромашка',
            'comment' => 'Срочно к зиме'
        ], $overrides);
    }

    private function pricedProduct(string $name, NomenclatureKind $kind = NomenclatureKind::Product): Product
    {
        $nomenclature = Nomenclature::factory()->create(['name' => $name, 'kind' => $kind]);
        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => 540]);

        return $product;
    }

    /**
     * @param  int  $shifts  сколько смен шьётся заказ: 1000 ₽ × 10 шт. — одна смена при производительности 10 000
     */
    private function order(WorkshopSection $section, int $shifts = 1): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create();
        $product = Product::factory()->create();

        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => 1000.0]);
        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10 * $shifts
        ]);

        return $order->refresh();
    }

    private function storeCurrentPlan(): void
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = User::factory()->create()->id;
        $plan->is_current = true;
        $plan->save();
    }

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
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
}
